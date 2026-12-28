<?php

namespace App\Services\Auth;

use App\Models\ProviderInvitation;
use App\Models\User;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\Support\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use RuntimeException;

/** Vora administrator authority, shared by local and delegated management. */
final class ApplicationAdministrators
{
    public function eligible(User $user): bool
    {
        return ! $user->trashed() && $user->isAdmin() && $user->canLogin() && $user->isApproved()
            && $user->hasVerifiedEmail() && ! $user->isBanned() && ! $user->isDeactivated();
    }

    /**
     * Call within the mutation transaction. All role writers lock in ID order.
     *
     * @return Collection<int, User>
     */
    public function lockDirectory(int $actorId, ?int $targetId): Collection
    {
        return User::withTrashed()->where(fn ($query) => $query->where('id', 1)->orWhere('is_admin', true)
            ->orWhereIn('id', array_filter([$actorId, $targetId])))
            ->orderBy('id')->lockForUpdate()->get();
    }

    /** @param Collection<int, User> $directory */
    public function canChange(User $actor, User $target, Collection $directory): bool
    {
        return $this->eligible($actor) && ! $target->isPrimaryAdmin() && $target->id !== $actor->id
            && ! ($this->eligible($target) && $directory->filter(fn (User $user): bool => $this->eligible($user))->count() <= 1);
    }

    /** Persist in the same transaction as a local role mutation, even if auth logging is disabled. */
    public function auditLocalChange(Request $request, User $actor, User $target, bool $previous): void
    {
        $this->audit([
            'user_id' => $target->id,
            'acting_user_id' => $actor->id,
            'email' => $target->email,
            'event' => 'application_admin_changed',
            'auth_method' => 'admin',
            'ip_address' => ClientIp::resolve($request),
            'user_agent' => $request->userAgent(),
            'metadata' => ['before' => ['application_admin' => $previous], 'after' => ['application_admin' => $target->isAdmin()]],
        ]);
    }

    /**
     * The same record as a change made by hand, naming the administrator who chose it. No address
     * or browser: the request, if there is one, is the new person's.
     */
    public function auditInvitedChange(ProviderInvitation $invitation, User $actor, User $target): void
    {
        $this->audit([
            'user_id' => $target->id,
            'acting_user_id' => $actor->id,
            'email' => $target->email,
            'event' => 'application_admin_changed',
            'auth_method' => 'invitation',
            'metadata' => ['before' => ['application_admin' => false], 'after' => ['application_admin' => true], 'invitation_id' => $invitation->id],
        ]);
    }

    /** The person joined, but the right asked for on their invitation could no longer be given. */
    public function auditInvitationRefusal(ProviderInvitation $invitation, ?User $actor, User $target, string $reason): void
    {
        $this->audit([
            'user_id' => $target->id,
            'acting_user_id' => $actor?->id,
            'email' => $target->email,
            'event' => 'invitation_admin_declined',
            'auth_method' => 'invitation',
            'succeeded' => false,
            'reason' => $reason,
            'metadata' => ['invitation_id' => $invitation->id],
        ]);
    }

    /** An administrator turned the choice on an invitation on or off, or took it over from another. */
    public function auditInvitationChoice(Request $request, User $actor, ProviderInvitation $invitation, bool $previous): void
    {
        $this->audit([
            'acting_user_id' => $actor->id,
            'email' => $invitation->email,
            'event' => 'invitation_admin_changed',
            'auth_method' => 'admin',
            'ip_address' => ClientIp::resolve($request),
            'user_agent' => $request->userAgent(),
            'metadata' => ['before' => ['application_admin' => $previous],
                'after' => ['application_admin' => $invitation->admin_requested_by_user_id !== null], 'invitation_id' => $invitation->id],
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function audit(array $attributes): void
    {
        $audit = AuthAuditLog::create(['succeeded' => true, ...$attributes]);
        if (! $audit->exists) {
            throw new RuntimeException('Application administrator audit was not persisted.');
        }
    }
}
