<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminIssueInvitesRequest;
use App\Http\Requests\Admin\AdminSignupSettingsRequest;
use App\Jobs\IssueProviderInviteAllowance;
use App\Models\InviteGrant;
use App\Models\User;
use App\Services\Admin\AdminActivityLog;
use App\Services\Auth\ProviderInviteRules;
use App\Services\Auth\SignIn;
use App\Services\InviteService;
use App\Services\SettingsService;
use App\Support\Locales;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminInviteController extends Controller
{
    /** Allowances added at the provider per minute when issuing to everyone, under its limit for this application. */
    private const PROVIDER_ISSUES_PER_MINUTE = 30;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly InviteService $invites,
        private readonly ProviderInviteRules $rules,
        private readonly AdminActivityLog $activity,
    ) {}

    /**
     * Admin invites & signups page (mounts the React UI).
     */
    public function index(): View
    {
        return view('admin.invites');
    }

    /**
     * JSON: account age settings, per-user invite balances and the referral tree.
     */
    public function apiIndex(Request $request): JsonResponse
    {
        $active = $this->rules->inForce($request->user());
        abort_if($active === null, 503, __('The identity provider could not confirm the invite rules.'));
        $balances = $this->balances($request->user(), $active);

        // Nodes for the referral tree. referrer_user_id is the inviter (recorded from
        // the identity provider's admissions, or a legacy local invite link); null =
        // joined without an invite (a root).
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

        return response()->json([
            'success' => true,
            'data' => [
                'settings' => [
                    'minimum_age' => $this->settings->minimumAge(),
                    'age_verification_required' => $this->settings->ageVerificationRequired(),
                    // Balances are the identity provider's allowances (docs/provider-invites.md).
                    'provider_invite_rules' => $active,
                ],
                // How many accounts "issue to all" would give invites to, for its confirmation.
                'issue_to_all_recipients' => $this->issueToAllRecipients($active)->count(),
                'users' => $users,
            ],
        ]);
    }

    /**
     * Update the account age settings.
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

        return response()->json([
            'success' => true,
            'data' => [
                'minimum_age' => $this->settings->minimumAge(),
                'age_verification_required' => $this->settings->ageVerificationRequired(),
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

        $quantity = (int) $data['quantity'];
        $expiresInDays = $expiresAt === null ? null : (int) $data['expires_in_days'];

        if ($this->rules->useProviderForIssue($request->user())) {
            return $this->issueToAllAtProvider($request, $quantity, $expiresAt, $expiresInDays);
        }

        $count = DB::transaction(function () use ($request, $quantity, $expiresAt, $expiresInDays): int {
            $count = $this->invites->issueToAll($quantity, $expiresAt, $request->user());
            if ($count > 0) {
                $this->recordIssueToAll($request, $quantity, $expiresInDays, $count, atProvider: false);
            }

            return $count;
        });

        return response()->json([
            'success' => true,
            'message' => "Issued {$data['quantity']} invite(s) to {$count} user(s).",
        ]);
    }

    /**
     * Queue one allowance per person at the provider, spaced to stay under its limit. Only
     * people bound to the provider can hold one.
     */
    private function issueToAllAtProvider(Request $request, int $quantity, ?CarbonInterface $expiresAt, ?int $expiresInDays): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        if (ProviderInviteRules::subject($admin) === null) {
            return response()->json(['success' => false, 'message' => __('Sign out and sign in again before issuing invites.')], 409);
        }

        // Queued work cannot be taken back, so the record is written first: if it
        // cannot be, nothing is queued.
        $recipients = $this->issueToAllRecipients(atProvider: true)->count();
        if ($recipients > 0) {
            $this->recordIssueToAll($request, $quantity, $expiresInDays, $recipients, atProvider: true);
        }

        $count = 0;
        $this->issueToAllRecipients(atProvider: true)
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
            'message' => Locales::sentences(
                __('Issuing invites at the identity provider. Invites for each user: :quantity. Users: :users.', ['quantity' => Locales::number($quantity), 'users' => Locales::number($count)]),
                trans_choice('This takes about :count minute.|This takes about :count minutes.', $minutes),
            ),
        ]);
    }

    private function recordIssueToAll(Request $request, int $quantity, ?int $expiresInDays, int $recipients, bool $atProvider): void
    {
        $this->activity->record($request, AdminActivityLog::INVITES_ISSUED_TO_ALL, null, [
            'quantity' => $quantity,
            'expires_in_days' => $expiresInDays,
            'recipients' => $recipients,
            'at_provider' => $atProvider,
        ]);
    }

    /**
     * The accounts "issue to all" gives invites to. At the provider, only people bound to it
     * can hold an allowance.
     *
     * @return Builder<User>
     */
    private function issueToAllRecipients(bool $atProvider): Builder
    {
        $query = $this->invites->issueToAllRecipients();

        return $atProvider
            ? $query->where('oauth_provider', SignIn::provider())->whereNotNull('oauth_subject')
            : $query;
    }

    /**
     * Invitations left per account: the provider's allowances under its invite rules (none when
     * it could not be read), otherwise this installation's grants.
     *
     * @return array<int, int>
     */
    private function balances(User $admin, bool $active): array
    {
        if ($active) {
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
}
