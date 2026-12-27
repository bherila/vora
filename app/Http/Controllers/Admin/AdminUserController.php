<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AppealReview;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminBanUserRequest;
use App\Http\Requests\Admin\AdminIssueInvitesRequest;
use App\Http\Requests\Admin\AdminLegalHoldRequest;
use App\Http\Requests\Admin\AdminUpholdAppealRequest;
use App\Http\Requests\Admin\AdminUserIndexRequest;
use App\Http\Requests\Admin\AdminUserUpdateRequest;
use App\Models\HeldAppeal;
use App\Models\InviteGrant;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Admin\AdminActivityLog;
use App\Services\Admin\AttendeeAccess;
use App\Services\Auth\ApplicationAdministrators;
use App\Services\Auth\ProviderInviteRules;
use App\Services\Auth\SignIn;
use App\Services\Chat\ChatState;
use App\Services\InviteService;
use App\Services\Media\AccountStorageLimit;
use App\Services\Moderation\AccountModeration;
use App\Services\SettingsService;
use App\Services\UserAccountService;
use App\Support\PaginationMeta;
use BWH\Auth\OAuth\DelegatedAccess\DelegatedAccessException;
use BWH\Auth\OAuth\DelegatedAccess\TrustedUrl;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;

class AdminUserController extends Controller
{
    public function __construct(
        private readonly UserAccountService $accounts,
        private readonly InviteService $invites,
        private readonly ChatState $chatState,
        private readonly AccountModeration $moderation,
        private readonly AdminActivityLog $activity,
        private readonly SettingsService $settings,
        private readonly AccountStorageLimit $storageLimits,
        private readonly ApplicationAdministrators $administrators,
        private readonly ProviderInviteRules $inviteRules,
        private readonly AttendeeAccess $access,
    ) {}

    /**
     * Admin users page (mounts the React admin UI).
     */
    public function index(): View
    {
        return view('admin.users');
    }

    /**
     * JSON list of users for the admin UI. Includes soft-deleted accounts so an
     * admin can restore or permanently purge them.
     */
    public function apiIndex(AdminUserIndexRequest $request): JsonResponse
    {
        $query = $this->usersForStatus($request->validated('status', 'all'));
        $this->access->search($query, (string) $request->validated('search', ''));
        $page = $query->with(['invitedBy:id,display_name', 'restrictions', 'appealReviewedBy:id,name,display_name,deleted_at', 'heldAppeals.reviewedBy:id,name,display_name,deleted_at'])
            ->orderByDesc('id')->paginate(30);
        $balances = $this->inviteBalances($page->getCollection()->modelKeys(), $request->user());
        $defaultStorageLimit = $this->settings->defaultStorageLimitBytes();

        // Counts describe the whole directory, independent of the active
        // search, status and page, as the original filter buttons did.
        $counts = [];
        foreach (AdminUserIndexRequest::STATUSES as $status) {
            $counts[$status] = $this->usersForStatus($status)->count();
        }

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (User $u): array => $this->present($u, $defaultStorageLimit, $balances[$u->id] ?? 0)),
            'meta' => PaginationMeta::from($page),
            'counts' => $counts,
            'settings' => ['default_storage_limit_bytes' => $defaultStorageLimit],
        ]);
    }

    /** A deep link can name a deleted account or one outside the current page. */
    public function show(User $user): JsonResponse
    {
        $user->load(['invitedBy:id,display_name', 'restrictions']);

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes())]);
    }

    /** @return Builder<User> */
    private function usersForStatus(string $status): Builder
    {
        $query = User::withTrashed();
        if ($status === 'deleted') {
            return $query->whereNotNull('deleted_at');
        }
        if ($status !== 'all') {
            $query->whereNull('deleted_at');
        }

        return match ($status) {
            'pending' => $this->access->pending($query),
            'appeals' => $this->access->appealing($query),
            'restricted' => $query->whereHas('restrictions', fn (Builder $restrictions) => $restrictions->active()),
            'banned' => $query->whereNotNull('banned_at'),
            // User::isAdmin() also recognizes the primary account without a flag.
            'admins' => $query->where(fn (Builder $users) => $users->where('id', 1)->orWhere('is_admin', true)),
            default => $query,
        };
    }

    /**
     * Available invite balance per user (sum of remaining over non-expired
     * grants), computed in a single query to avoid an N+1 over the user list.
     *
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    private function inviteBalances(array $userIds, User $admin): array
    {
        // Under the provider's invite rules, its allowances (none when it could not be read).
        $active = $this->inviteRules->inForce($admin);
        if ($active === null) {
            return [];
        }
        if ($active) {
            return array_intersect_key($this->inviteRules->balances($admin) ?? [], array_flip($userIds));
        }

        return InviteGrant::query()
            ->whereIn('user_id', $userIds)
            ->where('remaining', '>', 0)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->selectRaw('user_id, SUM(remaining) as balance')
            ->groupBy('user_id')
            ->pluck('balance', 'user_id')
            ->map(fn ($v): int => (int) $v)
            ->all();
    }

    /**
     * Approve a pending account.
     */
    public function approve(Request $request, User $user): JsonResponse
    {
        $blocker = $this->access->approvalBlocker($user);
        if ($blocker !== null) {
            return response()->json([
                'success' => false,
                'reason' => $blocker,
                'message' => $this->access->message($blocker),
            ], 422);
        }

        // Approval never changes whether the account is enabled.
        DB::transaction(function () use ($request, $user): void {
            $user->forceFill([
                'approved_at' => now(),
                'approved_by_user_id' => $request->user()->id,
            ])->save();
            $this->activity->record($request, AdminActivityLog::ACCOUNT_APPROVED, $user);
        });

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes())]);
    }

    /**
     * Toggle admin / disabled flags, with self-protection guards.
     */
    public function update(AdminUserUpdateRequest $request, User $user): JsonResponse
    {
        $actor = $request->user();
        if (! array_key_exists('is_admin', $request->validated())) {
            return $this->applyUpdate($request, $user, $actor);
        }

        return DB::transaction(function () use ($request, $actor, $user): JsonResponse {
            $directory = $this->administrators->lockDirectory($actor->id, $user->id);
            $actor = $directory->firstWhere('id', $actor->id);
            $user = $directory->firstWhere('id', $user->id);
            if ($actor === null || $user === null || $user->trashed() || ! $this->administrators->eligible($actor)) {
                return $this->forbidden(__('Administrator authority is no longer available. Reload and try again.'));
            }
            $previous = $user->isAdmin();
            $response = $this->applyUpdate($request, $user, $actor, $this->administrators->canChange($actor, $user, $directory));
            if ($response->isSuccessful() && $previous !== $user->isAdmin()) {
                $this->administrators->auditLocalChange($request, $actor, $user, $previous);
            }

            return $response;
        });
    }

    private function applyUpdate(AdminUserUpdateRequest $request, User $user, User $actor, bool $roleEditable = false): JsonResponse
    {
        $data = $request->validated();

        if (array_key_exists('is_disabled', $data)) {
            if ($user->id === $actor->id || $user->isPrimaryAdmin()) {
                return $this->forbidden(__('You cannot disable this account.'));
            }
            $user->is_disabled = (bool) $data['is_disabled'];
        }

        if (array_key_exists('is_admin', $data)) {
            if ($user->isPrimaryAdmin() || ((bool) $data['is_admin'] !== $user->isAdmin() && ! $roleEditable)) {
                return $this->forbidden(__('You cannot change this administrator role.'));
            }
            $user->is_admin = (bool) $data['is_admin'];
        }

        if (array_key_exists('name_locked', $data)) {
            $user->name_locked = (bool) $data['name_locked'];
        }

        if (array_key_exists('id_verified', $data)) {
            $user->id_verified_at = (bool) $data['id_verified'] ? now() : null;
        }

        if (array_key_exists('can_receive_invites', $data)) {
            $user->can_receive_invites = (bool) $data['can_receive_invites'];
        }

        if (array_key_exists('trusted_inviter', $data)) {
            $user->trusted_inviter = (bool) $data['trusted_inviter'];
        }

        if (array_key_exists('library_enabled', $data)) {
            $user->library_enabled = (bool) $data['library_enabled'];
        }

        if (array_key_exists('event_uploads_auto_approved', $data)) {
            $user->event_uploads_auto_approved = (bool) $data['event_uploads_auto_approved'];
        }

        if (array_key_exists('share_links_enabled', $data)) {
            $user->share_links_enabled = (bool) $data['share_links_enabled'];
        }

        if (array_key_exists('uploads_auto_approved', $data)) {
            $user->uploads_auto_approved = (bool) $data['uploads_auto_approved'];
        }

        if (array_key_exists('storage_unlimited', $data)) {
            $user->storage_unlimited = (bool) $data['storage_unlimited'];
            if ($user->storage_unlimited) {
                $user->storage_limit_bytes = null;
            }
        }
        if (array_key_exists('storage_limit_bytes', $data)) {
            $user->storage_limit_bytes = $data['storage_limit_bytes'];
            // A finite value always means custom; null without an explicit
            // unlimited choice returns the account to the site default.
            if ($data['storage_limit_bytes'] !== null || ! array_key_exists('storage_unlimited', $data)) {
                $user->storage_unlimited = false;
            }
        }

        if (array_key_exists('birth_date', $data)) {
            if ($user->birth_date?->toDateString() !== $data['birth_date']) {
                $user->id_verified_at = null;
            }
            $user->birth_date = $data['birth_date'];
        }

        $stateChanged = $user->isDirty('is_disabled');
        $changes = $this->auditedChanges($user);
        $saved = DB::transaction(function () use ($request, $user, $changes): bool {
            if (! $user->saveOrFail()) {
                return false;
            }
            if ($changes !== []) {
                $this->activity->record($request, AdminActivityLog::ACCOUNT_UPDATED, $user, ['changes' => $changes]);
            }

            return true;
        });
        if (! $saved) {
            throw new RuntimeException('Account update was not persisted.');
        }
        if ($stateChanged) {
            $this->chatState->touchUserAndPeers($user);
        }

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes())]);
    }

    /**
     * Ban an account. Banned users can still log in but are gated to the ban
     * notice (appeal/deactivate/delete). `hide_content` also hides their content.
     */
    public function ban(AdminBanUserRequest $request, User $user): JsonResponse
    {
        $actor = $request->user();

        if ($user->id === $actor->id || $user->isPrimaryAdmin()) {
            return $this->forbidden(__('You cannot ban this account.'));
        }

        $data = $request->validated();
        $hideContent = (bool) ($data['hide_content'] ?? false);
        DB::transaction(function () use ($request, $user, $actor, $data, $hideContent): void {
            $this->moderation->ban($user, $actor, $data['reason'] ?? null, $hideContent);
            $this->activity->record($request, AdminActivityLog::ACCOUNT_BANNED, $user, [
                'hides_content' => $hideContent,
                'reason_shown' => $user->ban_reason !== null,
            ]);
        });

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes())]);
    }

    /**
     * Lift a ban. Clears the ban state and any recorded appeal.
     */
    public function unban(Request $request, User $user): JsonResponse
    {
        DB::transaction(function () use ($request, $user): void {
            $wasBanned = $user->isBanned();
            $this->moderation->unban($user);
            if ($wasBanned) {
                $this->activity->record($request, AdminActivityLog::ACCOUNT_UNBANNED, $user);
            }
        });

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes())]);
    }

    /**
     * Mark the person's appeal reviewed with the ban or restriction kept. Only
     * the appeal the admin read can be closed: one sent since stays open, and
     * the answer carries it so the page can show it.
     */
    public function upholdAppeal(AdminUpholdAppealRequest $request, User $user): JsonResponse
    {
        $data = $request->validated();
        $result = DB::transaction(function () use ($request, $user, $data): AppealReview {
            $result = $this->moderation->upholdAppeal($user, $request->user(), $data['appeal_version'], $data['note'] ?? null);
            if ($result === AppealReview::Upheld) {
                $this->activity->record($request, AdminActivityLog::APPEAL_UPHELD, $user, [
                    'suspended' => $user->isBanned(),
                    'capabilities' => array_values($user->restrictions->filter(fn (UserRestriction $restriction): bool => $restriction->isActive())
                        ->map(fn (UserRestriction $restriction): string => $restriction->capability->value)->unique()->all()),
                    'note_added' => $user->ban_appeal_review_note !== null,
                ]);
            }

            return $result;
        });
        $message = match ($result) {
            AppealReview::Upheld => null,
            AppealReview::Changed => __('This person has changed their appeal since you opened it. Read the new one, then decide.'),
            AppealReview::NotWaiting => __('This appeal is no longer waiting for an answer.'),
        };

        return response()->json([
            'success' => $message === null,
            ...($message === null ? [] : ['message' => $message]),
            'data' => $this->present($user, $this->settings->defaultStorageLimitBytes()),
        ], $message === null ? 200 : 409);
    }

    /**
     * Place or lift a legal hold. Independent of the ban state; blocks the user
     * from deleting their account while active.
     */
    public function legalHold(AdminLegalHoldRequest $request, User $user): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($request, $user, $data): void {
            $wasOnHold = $user->isOnLegalHold();
            if ((bool) $data['on_hold']) {
                $this->moderation->placeLegalHold($user, $request->user(), $data['note'] ?? null);
                $this->activity->record($request, AdminActivityLog::LEGAL_HOLD_PLACED, $user, ['already_on_hold' => $wasOnHold]);
            } elseif ($wasOnHold) {
                $this->moderation->releaseLegalHold($user);
                $this->activity->record($request, AdminActivityLog::LEGAL_HOLD_RELEASED, $user);
            } else {
                $this->moderation->releaseLegalHold($user);
            }
        });

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes())]);
    }

    /**
     * Issue (top up) an invite grant to this specific user.
     */
    public function issueInvites(AdminIssueInvitesRequest $request, User $user): JsonResponse
    {
        $data = $request->validated();
        $expiresAt = isset($data['expires_in_days']) && $data['expires_in_days'] !== null
            ? now()->addDays((int) $data['expires_in_days'])
            : null;

        if ($this->inviteRules->useProviderForIssue($request->user())) {
            $response = $this->issueAtProvider($request->user(), $user, (int) $data['quantity'], $expiresAt);
            if ($response->isSuccessful()) {
                $this->activity->record($request, AdminActivityLog::INVITES_ISSUED, $user, [
                    'quantity' => (int) $data['quantity'],
                    'expires_in_days' => $expiresAt === null ? null : (int) $data['expires_in_days'],
                    'at_provider' => true,
                ]);
            }

            return $response;
        }

        $grant = $this->invites->issueGrant($user, (int) $data['quantity'], $expiresAt, $request->user());

        if ($grant === null) {
            return response()->json([
                'success' => false,
                'message' => __('This user cannot receive invites.'),
            ], 422);
        }
        $this->activity->record($request, AdminActivityLog::INVITES_ISSUED, $user, [
            'quantity' => (int) $data['quantity'],
            'expires_in_days' => $expiresAt === null ? null : (int) $data['expires_in_days'],
            'at_provider' => false,
        ]);

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes())]);
    }

    /** Add invitations to the person's allowance at the identity provider (docs/provider-invites.md). */
    private function issueAtProvider(User $admin, User $user, int $quantity, ?CarbonInterface $expiresAt): JsonResponse
    {
        if (! $user->can_receive_invites) {
            return response()->json(['success' => false, 'message' => __('This user cannot receive invites.')], 422);
        }
        if (ProviderInviteRules::subject($user) === null) {
            return response()->json(['success' => false, 'message' => __('This user has not signed in through the identity provider yet.')], 422);
        }

        try {
            $allowance = $this->inviteRules->give($admin, $user, $quantity, $expiresAt);
        } catch (InvalidArgumentException) {
            return response()->json(['success' => false, 'message' => __('Sign out and sign in again before issuing invites.')], 409);
        } catch (ApplicationInvitationRateLimited) {
            return response()->json(['success' => false, 'message' => __('Too many changes at the identity provider. Try again in a minute.')], 429);
        } catch (ApplicationInvitationException $failed) {
            Log::warning('Invitations could not be added to a person\'s allowance at the provider.', ['user_id' => $user->id, 'error' => $failed->error->value]);

            return response()->json(['success' => false, 'message' => __('The identity provider could not do that right now. Try again later.')], 503);
        }

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes(), $allowance->expired ? 0 : $allowance->remaining)]);
    }

    /**
     * Permanently delete (purge) a user and all their media, characters, and
     * storage objects. Never the actor or the primary admin.
     *
     * A committed purge refuses the provider identity until an administrator
     * lifts the refusal under Refused sign-ins.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->id === $request->user()->id || $user->isPrimaryAdmin()) {
            return $this->forbidden(__('You cannot delete this account.'));
        }

        // A legal hold preserves the account and its data; it must block the admin
        // purge too, not just the user's self-service delete. Lift the hold first.
        if ($user->isOnLegalHold()) {
            return $this->forbidden(__('This account is under a legal hold and cannot be deleted. Lift the hold first.'));
        }

        $purgedId = $user->id;
        $this->accounts->purge($user, $request->user(), fn () => $this->activity->recordPurge($request, $purgedId, refusedSignIn: true));

        return response()->json(['success' => true, 'message' => __('User permanently deleted.')]);
    }

    /**
     * Restore a soft-deleted account.
     */
    public function restore(Request $request, User $user): JsonResponse
    {
        if ($user->trashed()) {
            DB::transaction(function () use ($request, $user): void {
                $user->restore();
                $this->activity->record($request, AdminActivityLog::ACCOUNT_RESTORED, $user);
            });
            $this->chatState->touchUserAndPeers($user);
        }

        return response()->json(['success' => true, 'data' => $this->present($user, $this->settings->defaultStorageLimitBytes())]);
    }

    /**
     * What an account update changes, for the activity log: each setting's
     * value before and after. A changed birth date is noted without either
     * value, and the administrator role has its own audit event.
     *
     * @return array<string, array{from: bool|int|null, to: bool|int|null}|string>
     */
    private function auditedChanges(User $user): array
    {
        $changes = [];
        foreach (['is_disabled', 'name_locked', 'can_receive_invites', 'trusted_inviter', 'library_enabled',
            'event_uploads_auto_approved', 'share_links_enabled', 'uploads_auto_approved', 'storage_unlimited'] as $field) {
            if ($user->isDirty($field)) {
                $changes[$field] = ['from' => (bool) $user->getOriginal($field), 'to' => (bool) $user->getAttribute($field)];
            }
        }
        if ($user->isDirty('storage_limit_bytes')) {
            $from = $user->getOriginal('storage_limit_bytes');
            $to = $user->getAttribute('storage_limit_bytes');
            $changes['storage_limit_bytes'] = ['from' => $from === null ? null : (int) $from, 'to' => $to === null ? null : (int) $to];
        }
        if ($user->isDirty('id_verified_at')) {
            $changes['id_verified'] = ['from' => $user->getOriginal('id_verified_at') !== null, 'to' => $user->getAttribute('id_verified_at') !== null];
        }
        if ($user->isDirty('birth_date')) {
            $changes['birth_date'] = 'changed';
        }

        // Re-verifying, or a value that only changed type, is not a change.
        return array_filter($changes, fn (array|string $change): bool => ! is_array($change) || $change['from'] !== $change['to']);
    }

    /**
     * Identity support context only; never changes a binding or grants provider authority.
     *
     * @return array<string, mixed>
     */
    private function identityContext(User $user): array
    {
        $provider = $user->oauth_provider;
        $subject = $user->oauth_subject;
        $complete = is_string($provider) && $provider !== '' && is_string($subject) && $subject !== '';
        $binding = match (true) {
            $provider === null && $subject === null => 'local',
            ! $complete => 'incomplete',
            $provider === SignIn::provider() => 'configured_provider',
            default => 'other_provider',
        };
        $url = null;
        if ($binding === 'configured_provider') {
            $candidate = SignIn::accountSettingsUrl();
            if ($candidate !== null) {
                try {
                    TrustedUrl::validate((string) config('bherila-auth.oauth_client.base_url'), issuer: true);
                    TrustedUrl::validate($candidate);
                    $url = $candidate;
                } catch (DelegatedAccessException) {
                    // A configuration error must not become a credential handoff.
                }
            }
        }

        return [
            'sign_in_mode' => SignIn::mode(),
            'configured_provider' => SignIn::provider(),
            'binding' => $binding,
            'provider' => $provider,
            'subject' => $subject,
            'provider_account_url' => $url,
        ];
    }

    /** @return array<string, mixed> */
    private function present(User $user, ?int $defaultStorageLimit, ?int $balance = null): array
    {
        $balance ??= $this->inviteBalances([$user->id], auth()->user())[$user->id] ?? 0;
        $referrer = $user->invitedBy;
        $user->loadMissing('heldAppeals.reviewedBy:id,name,display_name,deleted_at');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'display_name' => $user->display_name,
            'birth_date' => $user->birth_date?->toDateString(),
            'email' => $user->email,
            'identity' => $this->identityContext($user),
            'is_admin' => $user->isAdmin(),
            'is_disabled' => (bool) $user->is_disabled,
            'is_deactivated' => $user->isDeactivated(),
            'is_deleted' => $user->trashed(),
            'deactivated_at' => $user->deactivated_at?->toIso8601String(),
            'deleted_at' => $user->deleted_at?->toIso8601String(),
            'is_approved' => $user->isApproved(),
            'event_uploads_auto_approved' => (bool) $user->event_uploads_auto_approved,
            'share_links_enabled' => (bool) $user->share_links_enabled,
            'uploads_auto_approved' => (bool) $user->uploads_auto_approved,
            'email_verified' => $user->hasVerifiedEmail(),
            'id_verified' => $user->id_verified_at !== null,
            'birth_date_verified' => $user->id_verified_at !== null,
            'name_locked' => (bool) $user->name_locked,
            'id_verified_at' => $user->id_verified_at?->toIso8601String(),
            'approved_at' => $user->approved_at?->toIso8601String(),
            // Why Approve is unavailable (AttendeeAccess reasons); null once approved or when it can be.
            'approval_blocker' => $user->isApproved() ? null : $this->access->approvalBlocker($user),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),

            // Invites & moderation.
            'invite_balance' => $balance,
            'can_receive_invites' => (bool) $user->can_receive_invites,
            'trusted_inviter' => (bool) $user->trusted_inviter,
            'library_enabled' => (bool) $user->library_enabled,
            'storage_limit_bytes' => $user->storage_limit_bytes,
            'storage_unlimited' => (bool) $user->storage_unlimited,
            'effective_storage_limit_bytes' => $this->storageLimits->resolve($user, $defaultStorageLimit),
            'is_banned' => $user->isBanned(),
            'banned_at' => $user->banned_at?->toIso8601String(),
            'ban_reason' => $user->ban_reason,
            'ban_hides_content' => (bool) $user->ban_hides_content,
            'ban_appeal_message' => $user->ban_appeal_message,
            'ban_appeal_at' => $user->ban_appeal_at?->toIso8601String(),
            'appeal_waiting' => $user->hasAppealWaiting(),
            'appeal_version' => $user->appealVersion(),
            'appeal_reviewed_at' => $user->ban_appeal_reviewed_at?->toIso8601String(),
            'appeal_reviewed_by' => $user->appealReviewedBy?->display_name ?? $user->appealReviewedBy?->name,
            'appeal_review_note' => $user->ban_appeal_review_note,
            'held_appeals' => $user->heldAppeals->sortByDesc('id')->map(fn (HeldAppeal $appeal): array => [
                'id' => $appeal->id,
                'message' => $appeal->message,
                'sent_at' => $appeal->sent_at?->toIso8601String(),
                'reviewed_at' => $appeal->reviewed_at?->toIso8601String(),
                'reviewed_by' => $appeal->reviewedBy?->display_name ?? $appeal->reviewedBy?->name,
                'review_note' => $appeal->review_note,
            ])->values(),
            'is_on_legal_hold' => $user->isOnLegalHold(),
            'legal_hold_note' => $user->legal_hold_note,
            'referrer_user_id' => $referrer?->id,
            'referrer_display_name' => $referrer?->display_name,
            'restrictions' => $user->restrictions
                ->sortByDesc('id')
                ->map(fn ($restriction): array => [
                    'id' => $restriction->id,
                    'capability' => $restriction->capability->value,
                    'label' => $restriction->capability->label(),
                    'reason' => $restriction->reason,
                    'expires_at' => $restriction->expires_at?->toIso8601String(),
                    'lifted_at' => $restriction->lifted_at?->toIso8601String(),
                    'created_at' => $restriction->created_at?->toIso8601String(),
                    'active' => $restriction->isActive(),
                ])
                ->values(),
        ];
    }

    private function forbidden(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 403);
    }
}
