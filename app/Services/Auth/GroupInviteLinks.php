<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Auth\Concerns\ActsAtProvider;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\CreatedInviteCode;
use BWH\Auth\OAuth\Invitations\InviteCode;
use BWH\Auth\OAuth\Invitations\ReservedInviteCodes;
use Illuminate\Support\Facades\DB;

/**
 * Administrative site admissions backed by the sender's invitation balance.
 * There is no event entitlement or administrator request. Only the creation response contains the generated URL.
 */
final class GroupInviteLinks
{
    use ActsAtProvider;

    public function __construct(
        private readonly ReservedInviteCodes $codes,
        private readonly ProviderInviteRules $rules,
        private readonly ApplicationAdministrators $administrators,
    ) {}

    public static function supported(): bool
    {
        return config('provider-invites.group_links') ?? (SignIn::mode() === SignIn::PROVIDER);
    }

    private function actor(User $actor, bool $lock = false): string
    {
        abort_unless(self::supported(), 404);
        $current = $lock ? $this->lockInviter($actor->id) : $actor->fresh();
        abort_unless($current && $this->administrators->eligible($current) && $this->subject($current) === $this->subject($actor), 403);

        return $this->subject($current);
    }

    /** @return list<InviteCode> */
    private function groups(string $subject): array
    {
        $codes = $this->call(fn () => $this->codes->reservedCodes($subject));

        return array_values(array_filter($codes, static fn (InviteCode $code): bool => $code->payload === null && $code->expiresAt !== null && $code->label !== null));
    }

    /** @return list<array<string,mixed>> */
    public function listing(User $actor): array
    {
        return array_map($this->present(...), $this->groups($this->actor($actor)));
    }

    /** @return array{link:array<string,mixed>,url:string} */
    public function make(User $actor, int $maxUses, int $days, string $label): array
    {
        abort_unless(self::supported(), 404);
        $inForce = $this->rules->inForce($actor, fresh: true);
        if ($inForce === null) {
            throw ApplicationInvitationException::for(ApplicationInvitationError::Unavailable);
        }
        abort_unless($inForce, 403, __('Invite links are not turned on for this site.'));

        // Do not retry a provider write on a database retry.
        return DB::transaction(function () use ($actor, $maxUses, $days, $label): array {
            $subject = $this->actor($actor, true);
            try {
                $made = $this->call(fn (): CreatedInviteCode => $this->codes->reserveCode($subject, $maxUses,
                    label: $label === '' ? __('Group link') : $label, expiresAt: now()->utc()->addDays($days)));
            } finally {
                $this->rules->forget($actor);
            }

            return ['link' => $this->present($made->code),
                'url' => rtrim((string) config('bherila-auth.oauth_client.base_url'), '/').'/codes?'.http_build_query(['code' => $made->plaintext])];
        });
    }

    /** @return array<string,mixed> */
    public function revoke(User $actor, int $id): array
    {
        return DB::transaction(function () use ($actor, $id): array {
            $subject = $this->actor($actor, true);
            // The provider's administrative endpoint can also revoke personal and
            // event invitations. Never pass an arbitrary submitted ID through.
            abort_unless(collect($this->groups($subject))->containsStrict('id', $id), 404);
            try {
                return $this->present($this->call(fn (): InviteCode => $this->codes->revokeCode($subject, $id)));
            } finally {
                $this->rules->forget($actor);
            }
        });
    }

    /** @return array<string,mixed> */
    private function present(InviteCode $code): array
    {
        return ['id' => $code->id, 'label' => $code->label,
            'max_uses' => $code->maxUses, 'uses' => $code->uses, 'status' => $code->status,
            'expires_at' => $code->expiresAt?->format(DATE_ATOM)];
    }
}
