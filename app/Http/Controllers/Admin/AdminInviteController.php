<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminIssueInvitesRequest;
use App\Http\Requests\Admin\AdminSignupSettingsRequest;
use App\Models\Invite;
use App\Models\InviteGrant;
use App\Models\User;
use App\Jobs\IssueProviderInviteAllowance;
use App\Services\Auth\ProviderInviteRules;
use App\Services\Auth\SignIn;
use App\Services\InviteService;
use App\Services\SettingsService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminInviteController extends Controller
{
    /** Allowances added at the provider per minute when issuing to everyone, under its limit for this application. */
    private const PROVIDER_ISSUES_PER_MINUTE = 30;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly InviteService $invites,
        private readonly ProviderInviteRules $rules,
    ) {}

    /**
     * Admin invites & signups page (mounts the React UI).
     */
    public function index(): View
    {
        return view('admin.invites');
    }

    /**
     * JSON: signup settings, per-user invite balances, the referral tree, and
     * recent invites.
     */
    public function apiIndex(Request $request): JsonResponse
    {
        $balances = $this->balances($request->user());

        // Nodes for the referral tree. referrer_user_id is the inviter (through an
        // invite link here, or the identity provider's admission); null = signed up
        // without an invite (a root).
        // Include soft-deleted accounts so a deleted invitee (and its descendants)
        // stays linked in the chain instead of being promoted to spurious roots.
        $users = User::withTrashed()
            ->orderBy('id')
            ->get(['id', 'display_name', 'trusted_inviter', 'banned_at', 'invited_by_user_id', 'oauth_provider', 'oauth_subject'])
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'display_name' => $u->display_name,
                'referrer_user_id' => $u->invited_by_user_id,
                'trusted_inviter' => (bool) $u->trusted_inviter,
                'is_banned' => $u->banned_at !== null,
                'balance' => $balances[$u->id] ?? 0,
            ]);

        $recentInvites = Invite::query()
            ->with(['inviter:id,display_name', 'invitedUser:id,display_name'])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (Invite $invite): array => [
                'uuid' => $invite->uuid,
                'inviter' => $invite->inviter?->display_name,
                'invited_user' => $invite->invitedUser?->display_name,
                'status' => $this->inviteStatus($invite),
                'expires_at' => $invite->expires_at?->toIso8601String(),
                'created_at' => $invite->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'settings' => [
                    'minimum_age' => $this->settings->minimumAge(),
                    'age_verification_required' => $this->settings->ageVerificationRequired(),
                    'public_signups_enabled' => $this->settings->publicSignupsEnabled(),
                    'default_new_user_invites' => $this->settings->defaultNewUserInvites(),
                    'default_new_user_invite_expiry_days' => $this->settings->defaultNewUserInviteExpiryDays(),
                    // Balances are the identity provider's allowances (docs/provider-invites.md).
                    'provider_invite_rules' => ProviderInviteRules::enabled(),
                ],
                'users' => $users,
                'recent_invites' => $recentInvites,
            ],
        ]);
    }

    /**
     * Update signup settings (toggle public signups, default new-user invites).
     */
    public function updateSettings(AdminSignupSettingsRequest $request): JsonResponse
    {
        $data = $request->validated();

        if (array_key_exists('minimum_age', $data)) {
            $this->settings->set(SettingsService::MINIMUM_AGE, $data['minimum_age'] === null ? '' : (int) $data['minimum_age']);
        }
        if (array_key_exists('age_verification_required', $data)) {
            $this->settings->set(SettingsService::AGE_VERIFICATION_REQUIRED, (bool) $data['age_verification_required']);
        }

        if (array_key_exists('public_signups_enabled', $data)) {
            $this->settings->set(SettingsService::PUBLIC_SIGNUPS_ENABLED, (bool) $data['public_signups_enabled']);
        }

        if (array_key_exists('default_new_user_invites', $data)) {
            $this->settings->set(SettingsService::DEFAULT_NEW_USER_INVITES, (int) $data['default_new_user_invites']);
        }

        if (array_key_exists('default_new_user_invite_expiry_days', $data)) {
            $this->settings->set(
                SettingsService::DEFAULT_NEW_USER_INVITE_EXPIRY_DAYS,
                $data['default_new_user_invite_expiry_days'] === null ? '' : (int) $data['default_new_user_invite_expiry_days'],
            );
        }

        return response()->json([
            'success' => true,
            'data' => [
                'minimum_age' => $this->settings->minimumAge(),
                'age_verification_required' => $this->settings->ageVerificationRequired(),
                'public_signups_enabled' => $this->settings->publicSignupsEnabled(),
                'default_new_user_invites' => $this->settings->defaultNewUserInvites(),
                'default_new_user_invite_expiry_days' => $this->settings->defaultNewUserInviteExpiryDays(),
            ],
        ]);
    }

    /**
     * Issue invites to every user permitted to receive them.
     */
    public function issueToAll(AdminIssueInvitesRequest $request): JsonResponse
    {
        $data = $request->validated();
        $expiresAt = isset($data['expires_in_days']) && $data['expires_in_days'] !== null
            ? now()->addDays((int) $data['expires_in_days'])
            : null;

        if (ProviderInviteRules::enabled()) {
            return $this->issueToAllAtProvider((int) $data['quantity'], $expiresAt, $request->user());
        }

        $count = $this->invites->issueToAll((int) $data['quantity'], $expiresAt, $request->user());

        return response()->json([
            'success' => true,
            'message' => "Issued {$data['quantity']} invite(s) to {$count} user(s).",
        ]);
    }

    /**
     * Queue one allowance per person at the provider, spaced to stay under its limit. Only
     * people bound to the provider can hold one.
     */
    private function issueToAllAtProvider(int $quantity, ?CarbonInterface $expiresAt, User $admin): JsonResponse
    {
        if (ProviderInviteRules::subject($admin) === null) {
            return response()->json(['success' => false, 'message' => 'Sign out and sign in again before issuing invites.'], 409);
        }

        $count = 0;
        User::query()
            ->where('can_receive_invites', true)
            ->whereNull('deactivated_at')
            ->where('is_disabled', false)
            ->whereNull('banned_at')
            ->where('oauth_provider', SignIn::provider())
            ->whereNotNull('oauth_subject')
            ->chunkById(200, function ($users) use ($quantity, $expiresAt, $admin, &$count): void {
                foreach ($users as $user) {
                    IssueProviderInviteAllowance::dispatch($user->id, $admin->id, $quantity, $expiresAt?->toIso8601String())
                        ->delay(now()->addMinutes(intdiv($count, self::PROVIDER_ISSUES_PER_MINUTE)));
                    $count++;
                }
            });
        $minutes = max(1, (int) ceil($count / self::PROVIDER_ISSUES_PER_MINUTE));

        return response()->json([
            'success' => true,
            'message' => "Issuing {$quantity} invite(s) to {$count} user(s) at the identity provider. This takes about {$minutes} minute(s).",
        ]);
    }

    /**
     * Invitations left per account: the provider's allowances under its invite rules (none when
     * it could not be read), otherwise this installation's grants.
     *
     * @return array<int, int>
     */
    private function balances(User $admin): array
    {
        if (ProviderInviteRules::enabled()) {
            return $this->rules->balances($admin) ?? [];
        }

        return InviteGrant::query()
            ->where('remaining', '>', 0)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->selectRaw('user_id, SUM(remaining) as balance')
            ->groupBy('user_id')
            ->pluck('balance', 'user_id')
            ->map(fn ($v): int => (int) $v)
            ->all();
    }

    private function inviteStatus(Invite $invite): string
    {
        return match (true) {
            $invite->used_at !== null => 'used',
            $invite->revoked_at !== null => 'revoked',
            $invite->expires_at !== null && $invite->expires_at->isPast() => 'expired',
            default => 'active',
        };
    }
}
