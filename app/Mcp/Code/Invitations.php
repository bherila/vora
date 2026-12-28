<?php

namespace App\Mcp\Code;

use App\Mcp\UploadConnection;
use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\Auth\ProviderInvitationService;
use App\Services\Auth\ProviderInviteRules;
use App\Services\Auth\SignIn;
use BWH\Auth\OAuth\Invitations\InvitationReview;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

final class Invitations
{
    public function __construct(
        private UploadConnection $connection,
        private ProviderInvitationService $service,
        private ProviderInviteRules $rules,
        private InvitationReview $review,
    ) {}

    public static function catalog(User $actor): array
    {
        $catalog = [
            'invite_permissions' => '{} Current permission and remaining invites (null = no quota), and whether provider rules apply.',
            'invite_history' => '{after?: number} Status of site invitations you can manage, 50 per page. No email addresses. Pass next_after as after.',
            'preview_invites' => '{action: send|resend|revoke, recipients: string[1..20]} For send, supply email addresses. For resend/revoke, supply IDs from invite_history as strings. Return the review URL for the inviter. Never confirms or sends.',
        ];
        if ($actor->isAdmin()) {
            $catalog['invite_tree'] = '{after?: number} Admin only. User IDs and their first inviter IDs, 50 per page. Pass next_after as after. No names or addresses.';
        }

        return $catalog;
    }

    public function binding(User $actor): string
    {
        $grant = $this->connection->invitationGrant($actor);
        abort_unless($grant, 409);

        return 'site-invites:'.$actor->id.':'.$grant;
    }

    public function run(User $actor, string $name, array $args): array
    {
        abort_unless(isset(self::catalog($actor)[$name]) && $this->connection->invitationGrant($actor) === $this->connection->reviewGrant($actor), 403);
        $binding = $this->binding($actor);
        if ($name === 'invite_permissions') {
            abort_if($args, 422);
            $provider = $this->rules->inForce($actor);
            abort_if($provider === null, 503);

            return ['allowed' => $this->service->canInvite($actor), 'remaining' => $this->service->remaining($actor),
                'provider_rules' => $provider, 'administrator' => $actor->isAdmin()];
        }
        if ($name === 'preview_invites') {
            abort_unless(RateLimiter::attempt('invite-proposal:'.$actor->id, 10, fn () => true), 429);
            abort_if(array_diff_key($args, ['action' => 1, 'recipients' => 1]), 422);
            $data = Validator::make($args, [
                'action' => ['required', 'string', 'in:send,resend,revoke'],
                'recipients' => ['required', 'array', 'list', 'min:1', 'max:'.InvitationReview::LIMIT],
                'recipients.*' => ['required', 'string', 'distinct:ignore_case', 'max:254'],
            ])->validate();
            $action = $data['action'];
            $targets = $data['recipients'];
            if ($action === 'send') {
                $this->checkBalance($actor, count($targets));
            } else {
                $targets = array_map(fn ($id) => $this->fingerprint($this->pending($actor, $id)), $targets);
            }
            $id = $this->review->propose($binding, $action, $targets);

            return ['action' => $action, 'count' => count($targets), 'review_url' => route('upload-agent.invitations', $id)];
        }
        abort_if(array_diff_key($args, ['after' => 1]), 422);
        $after = Validator::make($args, ['after' => ['sometimes', 'integer', 'min:0', 'max:9007199254740991']])->validate()['after'] ?? 0;
        $tree = $name === 'invite_tree';
        $query = $tree ? User::withTrashed()->select('id', 'invited_by_user_id')
            : ProviderInvitation::where('oauth_provider', SignIn::provider())
                ->when(! $actor->isAdmin(), fn ($q) => $q->where('inviter_user_id', $actor->id));
        $rows = $query->where('id', '>', $after)->orderBy('id')->limit(51)->get();
        $page = $rows->take(50);

        return ['items' => $page->map(fn ($item) => $tree
            ? ['id' => $item->id, 'parent' => $item->invited_by_user_id]
            : ['id' => (string) $item->id, 'status' => $item->status === ProviderInvitation::PENDING && $item->expires_at->isPast() ? 'expired' : $item->status,
                'email_sent' => $item->email_sent, 'expires_at' => $item->expires_at->toIso8601String(),
                'created_at' => $item->created_at?->toIso8601String()])->all(),
            'next_after' => $rows->count() > 50 ? $page->last()->id : null];
    }

    public function checkBalance(User $actor, int $count): void
    {
        $this->rules->forget($actor);
        $remaining = $this->service->remaining($actor);
        abort_if($remaining !== null && $remaining < $count, 409);
    }

    private function pending(User $actor, string $id): ProviderInvitation
    {
        abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $id), 422);
        $row = ProviderInvitation::where('oauth_provider', SignIn::provider())->where('status', ProviderInvitation::PENDING)->find($id);
        abort_unless($row && $this->service->canManage($actor, $row), 409);

        return $row;
    }

    private function fingerprint(ProviderInvitation $row): string
    {
        return $row->id.'-'.substr(hash('sha256', serialize([$row->provider_invitation_id, $row->email,
            $row->inviter_user_id, $row->admin_requested_by_user_id, $row->expires_at->timestamp, $row->email_sent, $row->getRawOriginal('updated_at')])), 0, 48);
    }

    public function target(User $actor, string $action, string $target): string|ProviderInvitation
    {
        if ($action === 'send') {
            // A resend invalidates an earlier acceptance link. Require a separate, explicit review.
            abort_if(ProviderInvitation::pendingTo(SignIn::provider(), $target)->exists(), 409);

            return $target;
        }
        $row = $this->pending($actor, explode('-', $target, 2)[0]);
        abort_unless(hash_equals($this->fingerprint($row), $target), 409);

        return $row;
    }
}
