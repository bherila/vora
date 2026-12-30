<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\StoreGroupInviteLinkRequest;
use App\Http\Requests\Auth\StoreInviteLinkRequest;
use App\Http\Requests\Auth\StoreProviderInvitationRequest;
use App\Http\Requests\Auth\UpdateInvitationAdministratorRequest;
use App\Models\InviteLink;
use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\Auth\ApplicationAdministrators;
use App\Services\Auth\GroupInviteLinks;
use App\Services\Auth\InviteLinkService;
use App\Services\Auth\ProviderInvitationService;
use App\Services\Auth\SignIn;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationActorNotEligible;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationInvalid;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationMisconfigured;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotPermitted;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Email invitations sent through the identity provider.
 *
 * The acceptance link the provider returns is a bearer credential: it is shown
 * once, to the person who asked, and never stored or logged here. A link someone
 * makes to share themselves is kept encrypted, for them alone (InviteLinkService).
 */
class ProviderInvitationController extends Controller
{
    /** Most recent invitations listed; older ones stay at the provider. */
    private const LIST_LIMIT = 200;

    public function __construct(
        private readonly ProviderInvitationService $invitations,
        private readonly InviteLinkService $links,
        private readonly ApplicationAdministrators $administrators,
    ) {}

    public function page(Request $request): Response
    {
        // The page carries the person's own working links.
        return response()->view('user.provider-invitations', ['initialData' => [
            'invitations' => $this->payload($request->user()),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->payload($request->user())])->header('Cache-Control', 'no-store');
    }

    public function store(StoreProviderInvitationRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->invitations->canInvite($user)) {
            return $this->failure(403, ProviderInvitationService::noInvites());
        }

        $this->invitations->reserveBrowserActions($request->user());
        try {
            [$invitation, $issued] = $this->invitations->create($user, $request->validated('email'), $request->boolean('grants_admin'));
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }

        return $this->issued($user, $invitation, $issued, 201);
    }

    public function resend(Request $request, ProviderInvitation $providerInvitation): JsonResponse
    {
        if (($refusal = $this->unmanageable($request->user(), $providerInvitation)) !== null) {
            return $refusal;
        }

        $this->invitations->reserveBrowserActions($request->user());
        try {
            $issued = $this->invitations->resend($request->user(), $providerInvitation);
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }

        return $this->issued($request->user(), $providerInvitation, $issued, 200);
    }

    public function revoke(Request $request, ProviderInvitation $providerInvitation): JsonResponse
    {
        if (($refusal = $this->unmanageable($request->user(), $providerInvitation)) !== null) {
            return $refusal;
        }

        $this->invitations->reserveBrowserActions($request->user());
        try {
            $this->invitations->revoke($request->user(), $providerInvitation);
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }

        return response()->json(['success' => true, 'data' => ['invitation' => $this->present($providerInvitation->refresh(), $request->user()->isAdmin())]]);
    }

    /** An administrator changes whether whoever accepts a pending invitation becomes one here. */
    public function administrator(UpdateInvitationAdministratorRequest $request, ProviderInvitation $providerInvitation): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (($refusal = $this->unmanageable($user, $providerInvitation)) !== null) {
            return $refusal;
        }

        $this->invitations->reserveBrowserActions($user);
        try {
            $this->invitations->chooseAdministrator($user, $providerInvitation, $request->boolean('grants_admin'));
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }

        return response()->json(['success' => true, 'data' => ['invitation' => $this->present($providerInvitation->refresh(), true)]]);
    }

    public function groups(Request $request, GroupInviteLinks $groups): JsonResponse
    {
        try {
            $links = $groups->listing($request->user());
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }

        return response()->json(['success' => true, 'data' => ['links' => $links]])->header('Cache-Control', 'private, no-store');
    }

    public function storeGroup(StoreGroupInviteLinkRequest $request, GroupInviteLinks $groups): JsonResponse
    {
        $this->invitations->reserveBrowserActions($request->user());
        try {
            $created = $groups->make($request->user(), $request->integer('max_uses'), $request->integer('expires_in_days', 30), trim((string) $request->validated('label')));
        } catch (ApplicationInvitationException $refused) {
            if ($refused->error === ApplicationInvitationError::InviteAllowanceSpent) {
                return $this->failure(403, __('You need one available invite per person.'));
            }
            if ($refused instanceof ApplicationInvitationInvalid) {
                return $this->failure(422, __('Could not create the group link.'));
            }

            return $this->refused($refused);
        }

        return response()->json(['success' => true, 'data' => $created], 201)->header('Cache-Control', 'private, no-store');
    }

    public function revokeGroup(Request $request, GroupInviteLinks $groups, int $codeId): JsonResponse
    {
        $this->invitations->reserveBrowserActions($request->user());
        try {
            $link = $groups->revoke($request->user(), $codeId);
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }

        return response()->json(['success' => true, 'data' => ['link' => $link]])->header('Cache-Control', 'private, no-store');
    }

    /** Make a link that invites one person. */
    public function storeLink(StoreInviteLinkRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->invitations->reserveBrowserActions($user);
        try {
            $link = $this->links->create($user);
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }

        return $this->linkResponse($link, $user, 201);
    }

    /** The person who made a link, or an administrator, cancels it. */
    public function cancelLink(Request $request, InviteLink $inviteLink): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($inviteLink->oauth_provider !== SignIn::provider() || ($inviteLink->inviter_user_id !== $user->id && ! $user->isAdmin())) {
            return $this->failure(404, __('Link not found.'));
        }
        if ($inviteLink->status !== InviteLink::ACTIVE) {
            return $this->failure(409, __('This link can no longer be cancelled.'));
        }
        $this->invitations->reserveBrowserActions($user);
        try {
            $this->links->cancel($inviteLink);
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }
        if ($inviteLink->status === InviteLink::USED) {
            return $this->failure(409, __('Someone already joined with this link.'));
        }

        return $this->linkResponse($inviteLink, $user, 200);
    }

    private function linkResponse(InviteLink $link, User $viewer, int $status): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['link' => $this->presentLink($link, $viewer)]], $status)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * The address goes only to the person who made the link, while it works.
     *
     * @return array<string, mixed>
     */
    private function presentLink(InviteLink $link, User $viewer): array
    {
        $status = $link->inviteLinkStatus();
        $inviter = $viewer->isAdmin() ? $link->inviter : null;

        return [
            'id' => $link->id,
            'status' => $status,
            'url' => $status === InviteLink::ACTIVE && $link->inviter_user_id === $viewer->id && $link->code !== null
                ? route('join', ['code' => $link->code]) : null,
            'expires_at' => $link->expires_at->toIso8601String(),
            'created_at' => $link->created_at?->toIso8601String(),
            'invited_by' => $inviter === null ? null : ($inviter->display_name ?: $inviter->name),
        ];
    }

    /** Only an invitation's sender or an administrator may act on it, and only while it is pending. */
    private function unmanageable(User $user, ProviderInvitation $invitation): ?JsonResponse
    {
        if ($invitation->oauth_provider !== SignIn::provider() || ! $this->invitations->canManage($user, $invitation)) {
            return $this->failure(404, __('Invitation not found.'));
        }
        if ($invitation->status !== ProviderInvitation::PENDING) {
            return $this->failure(409, __('This invitation is no longer pending.'));
        }

        return null;
    }

    private function issued(User $viewer, ProviderInvitation $invitation, IssuedInvitation $issued, int $status): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'invitation' => $this->present($invitation->refresh(), $viewer->isAdmin()),
            'link' => $issued->link(),
        ]], $status)->header('Cache-Control', 'no-store');
    }

    private function refused(ApplicationInvitationException $refused): JsonResponse
    {
        [$status, $message] = match (true) {
            $refused instanceof ApplicationInvitationInvalid => [422, $refused->errors['email'][0] ?? __('Enter a valid email address.')],
            $refused instanceof ApplicationInvitationRateLimited => [429, __('Too many invitations for now. Try again later.')],
            $refused instanceof ApplicationInvitationActorNotEligible => [403, __('Your sign-in account cannot send invitations for this site.')],
            $refused instanceof ApplicationInvitationNotPermitted => [403, match ($refused->error) {
                ApplicationInvitationError::InviteAllowanceSpent => ProviderInvitationService::noInvites(),
                ApplicationInvitationError::InviteAllowanceExpired => __('Your invites have expired. An administrator can issue you more.'),
                default => __('You cannot send invitations for this site.'),
            }],
            $refused instanceof ApplicationInvitationConflict => [409, match ($refused->error) {
                ApplicationInvitationError::InvitationAccepted => __('This invitation was already accepted.'),
                ApplicationInvitationError::ConcurrentInvitation => __('Another invitation to this address was being sent at the same moment. Try again.'),
                default => __('This invitation is no longer pending.'),
            }],
            $refused instanceof ApplicationInvitationNotFound => [404, __('The sign-in provider has no record of this invitation.')],
            $refused instanceof ApplicationInvitationMisconfigured => [503, __('Invitations are not available right now. Ask an administrator to check the sign-in provider settings.')],
            default => [503, __('The sign-in provider is unavailable. Try again shortly.')],
        };
        if ($status === 503) {
            // The reason and status only: never the address or a credential.
            Log::warning('Provider invitation request failed.', ['error' => $refused->error->value, 'status' => $refused->status]);
        }

        $response = $this->failure($status, $message);
        if ($refused->retryAfter !== null) {
            $response->header('Retry-After', (string) $refused->retryAfter);
        }

        return $response;
    }

    private function failure(int $status, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    /** @return array<string, mixed> */
    private function payload(User $user): array
    {
        $isAdmin = $user->isAdmin();
        $this->links->refreshFor($user);
        $links = InviteLink::query()
            ->where('oauth_provider', SignIn::provider())
            ->when(! $isAdmin, fn ($query) => $query->where('inviter_user_id', $user->id))
            ->with('inviter:id,name,display_name')
            ->latest('id')
            ->limit(self::LIST_LIMIT)
            ->get();
        $invitations = ProviderInvitation::query()
            ->where('oauth_provider', SignIn::provider())
            ->when(! $isAdmin, fn ($query) => $query->where('inviter_user_id', $user->id))
            ->with('inviter:id,name,display_name')
            ->latest('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return [
            'is_admin' => $isAdmin,
            // Whether to offer making the invited person an administrator.
            'can_grant_admin' => $this->administrators->eligible($user),
            // Null: no limit (administrators here, or the provider's rules say so).
            'balance' => $this->invitations->remaining($user),
            'can_invite' => $this->invitations->canInvite($user),
            // Links need the provider's invite rules, which count and return the invites they spend.
            'links_available' => $this->links->available($user),
            'group_links_available' => $isAdmin && GroupInviteLinks::supported(),
            'links' => $links->map(fn (InviteLink $link): array => $this->presentLink($link, $user))->all(),
            'invitations' => $invitations->map(fn (ProviderInvitation $invitation): array => $this->present($invitation, $isAdmin))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function present(ProviderInvitation $invitation, bool $forAdministrator): array
    {
        $inviter = $forAdministrator ? $invitation->inviter : null;
        $status = $invitation->status === ProviderInvitation::PENDING && $invitation->expires_at->isPast()
            ? 'expired'
            : $invitation->status;

        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'status' => $status,
            'email_sent' => $invitation->email_sent,
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
            // Administrators see every invitation, so they also see who sent it.
            'invited_by' => $inviter === null ? null : ($inviter->display_name ?: $inviter->name),
            // Whether whoever accepts becomes an administrator here, and what came of it.
            'admin_right' => $forAdministrator
                ? $invitation->admin_outcome ?? ($invitation->admin_requested_by_user_id === null ? null : 'requested')
                : null,
        ];
    }
}
