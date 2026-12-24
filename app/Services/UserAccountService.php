<?php

namespace App\Services;

use App\Models\AudienceMember;
use App\Models\Character;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatParticipant;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\MediaPlaybackAuditLog;
use App\Models\Post;
use App\Models\PrivacyAuditLog;
use App\Models\RefusedSignIn;
use App\Models\Story;
use App\Models\StoryInvolvement;
use App\Models\User;
use App\Services\Auth\ProviderInvitationService;
use App\Services\Chat\ChatPhotos;
use App\Services\Chat\ChatState;
use App\Services\Library\LibraryService;
use App\Services\Media\MediaService;
use App\Services\Media\VideoMomentService;
use BWH\Auth\Services\AuthAuditErasure;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Account lifecycle operations that span the database and object storage.
 */
class UserAccountService
{
    public function __construct(
        private readonly MediaService $media,
        private readonly ChatState $chatState,
        private readonly LibraryService $library,
        private readonly VideoMomentService $moments,
    ) {}

    /**
     * Permanently delete an account and release its media references, personas,
     * interest ratings, and follow requests. Other accounts' durable Library
     * references retain their stored bytes independently of this uploader.
     *
     * Storage objects are removed first because force-deleting the user only
     * cascades database rows, which would otherwise orphan the R2 objects.
     *
     * @param  (Closure(): void)|null  $record  writes the deletion's audit record, in the transaction that deletes the account
     */
    public function purge(User $user, ?User $admin = null, ?Closure $record = null): void
    {
        // A previously disabled account may still have links from before
        // revocation was enforced. Check before destructive storage work.
        DB::transaction(function () use ($user): void {
            $locked = User::withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->checkChatHolds($locked);
            if ($locked->is_disabled) {
                app(ProviderInvitationService::class)->revokeForRestriction($locked);
            } else {
                // Also prevent new invites if storage cleanup has to be retried.
                $locked->forceFill(['is_disabled' => true])->saveOrFail();
            }
        });

        foreach ($user->libraryItems()->get() as $item) {
            $this->library->remove($user, $item);
        }

        // The account's own moments on anyone's videos, with their captures.
        $this->moments->purgeForUser($user);

        // Leave attachments under their chat hold until the final transaction.
        $attached = ChatMessage::query()->whereNotNull('media_id')->select('media_id');
        foreach ($user->media()->withTrashed()->whereNotIn('id', $attached)->get() as $media) {
            if ($media instanceof Media) {
                $this->media->delete($media);
            }
        }

        DB::transaction(function () use ($user, $admin, $record): void {
            $locked = User::withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->checkChatHolds($locked);
            $this->chatState->touchUserAndPeers($user);
            $conversationIds = ChatParticipant::query()
                ->where('user_id', $user->id)
                ->pluck('conversation_id');
            // Cascading the thread also removes messages from surviving
            // senders. Release their chat-only uploads through normal retention.
            $photos = app(ChatPhotos::class);
            foreach (ChatMessage::query()->whereIn('conversation_id', $conversationIds)
                ->whereNotNull('media_id')->where('sender_user_id', '!=', $user->id)->lockForUpdate()->lazyById(100) as $message) {
                $photos->purge($message);
            }
            foreach ($user->media()->withTrashed()->lockForUpdate()->lazyById(100) as $media) {
                $this->media->delete($media);
            }
            $conversationUlids = ChatConversation::query()
                ->whereIn('id', $conversationIds)
                ->pluck('ulid');
            $messageUlids = ChatMessage::query()
                ->whereIn('conversation_id', $conversationIds)
                ->pluck('ulid');
            $wakeupKeys = $messageUlids->concat($conversationUlids);
            foreach ($wakeupKeys->chunk(100) as $wakeupKeyChunk) {
                DB::table('jobs')
                    ->where('queue', 'chat-notifications')
                    ->where(function ($jobs) use ($wakeupKeyChunk): void {
                        foreach ($wakeupKeyChunk as $wakeupKey) {
                            $jobs->orWhere('payload', 'like', '%'.$wakeupKey.'%');
                        }
                    })
                    ->delete();
            }

            $user->interestRatings()->delete();
            $user->pushSubscriptions()->delete();
            $user->notifications()->delete();

            // audience_members has no FK to its polymorphic target, and
            // force-deleting the user cascades stories/media at the DB level
            // without firing the model hook that prunes them. Clear the
            // allowlists for this user's content explicitly (same reason the
            // story "involves" tags are cleaned by hand below).
            $this->purgeAudienceMembers($user);

            // Notifications about this user's actions live in other users' rows as
            // a denormalized JSON snapshot (actor_id/actor_name). Erasure must
            // remove that PII too, like the privacy audit trail's actor handling.
            $characterIds = $user->characters()->withTrashed()->pluck('id');
            DB::table('notifications')
                ->where('data->actor_id', $user->id)
                ->orWhere('data->_actor_user_id', $user->id)
                ->orWhereIn('data->actor_character_id', $characterIds)
                ->delete();

            // Bulk character deletion bypasses the Character `deleting` hook, so
            // explicitly remove the polymorphic story "involves" tags pointing at
            // this user and their characters (these have no FK to cascade).
            StoryInvolvement::query()
                ->where('involvable_type', 'character')
                ->whereIn('involvable_id', $characterIds)
                ->delete();
            StoryInvolvement::query()
                ->where('involvable_type', 'user')
                ->where('involvable_id', $user->id)
                ->delete();

            // The history itself stays, unlinked by its foreign key.
            PrivacyAuditLog::query()->where('user_id', $user->id)->toBase()->update(PrivacyAuditLog::NO_NETWORK_DETAILS);
            MediaPlaybackAuditLog::query()->where('user_id', $user->id)->toBase()->update(['ip_address' => null, 'user_agent' => null]);
            // Finds the rows by account id, so it must run before the account goes.
            app(AuthAuditErasure::class)->erase($locked->id, $locked->email, $locked->oauth_subject);

            $user->characters()->delete();
            FollowRequest::query()
                ->where('requester_id', $user->id)
                ->orWhere('recipient_id', $user->id)
                ->delete();

            // Until deletion, the disabled account holds the binding. A refusal
            // must commit with the deletion, after both legal hold checks.
            if ($admin !== null) {
                RefusedSignIn::recordFor($locked, $admin);
            }
            if (! $locked->forceDelete()) {
                throw new \RuntimeException('Account deletion was cancelled.');
            }
            if ($record !== null) {
                $record();
            }
        });
    }

    /** An account cascade must not erase the other participant's held messages. */
    private function checkChatHolds(User $user): void
    {
        $threads = ChatParticipant::query()->where('user_id', $user->id)->select('conversation_id');
        $peers = ChatParticipant::query()->whereIn('conversation_id', $threads)
            ->whereIn('conversation_id', ChatMessage::query()->select('conversation_id'))
            ->select('user_id');
        $held = User::withTrashed()->whereIn('id', $peers)->orderBy('id')->lockForUpdate()
            ->get(['id', 'legal_hold_at'])->contains(fn (User $participant) => $participant->isOnLegalHold());
        abort_if($user->isOnLegalHold() || $held, 403, __('A legal hold protects data that would be deleted.'));
    }

    /**
     * Remove "specific people" allowlist grants attached to all of a user's
     * content before that content is cascade-deleted with the account.
     */
    private function purgeAudienceMembers(User $user): void
    {
        AudienceMember::query()
            ->where(function ($query) use ($user): void {
                $query->where('privacyable_type', (new Story)->getMorphClass())
                    ->whereIn('privacyable_id', $user->stories()->withTrashed()->select('id'));
            })
            ->orWhere(function ($query) use ($user): void {
                $query->where('privacyable_type', (new Media)->getMorphClass())
                    ->whereIn('privacyable_id', $user->media()->withTrashed()->select('id'));
            })
            ->orWhere(function ($query) use ($user): void {
                $query->where('privacyable_type', (new Post)->getMorphClass())
                    ->whereIn('privacyable_id', $user->posts()->withTrashed()->select('id'));
            })
            ->orWhere(function ($query) use ($user): void {
                $query->where('privacyable_type', (new Character)->getMorphClass())
                    ->whereIn('privacyable_id', $user->characters()->withTrashed()->select('id'));
            })
            // The user's own profile allowlist (they are the privacyable).
            ->orWhere(function ($query) use ($user): void {
                $query->where('privacyable_type', $user->getMorphClass())
                    ->where('privacyable_id', $user->id);
            })
            ->delete();
    }
}
