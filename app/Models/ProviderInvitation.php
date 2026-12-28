<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An admission invitation the identity provider sent for this installation.
 *
 * @property int $id
 * @property string $oauth_provider
 * @property int $provider_invitation_id
 * @property int|null $inviter_user_id
 * @property int|null $invite_grant_id
 * @property string $email
 * @property string $status
 * @property Carbon $expires_at
 * @property bool $email_sent
 * @property Carbon|null $status_checked_at when the provider was last asked how it stands
 * @property int|null $admin_requested_by_user_id the administrator who chose that whoever accepts becomes one
 * @property string|null $admin_outcome what came of that choice, once decided
 */
class ProviderInvitation extends Model
{
    public const PENDING = 'pending';

    public const REVOKED = 'revoked';

    /** A later invitation to the same address replaced it at the provider. */
    public const SUPERSEDED = 'superseded';

    public const ACCEPTED = 'accepted';

    /** The provider no longer treats it as pending, for a reason it did not say. */
    public const CLOSED = 'closed';

    /** Whoever accepted is an administrator here. */
    public const ADMIN_GRANTED = 'granted';

    /** They joined without the right: it could no longer be given. */
    public const ADMIN_DECLINED = 'declined';

    /** @var list<string> */
    protected $fillable = [
        'oauth_provider',
        'provider_invitation_id',
        'inviter_user_id',
        'invite_grant_id',
        'email',
        'status',
        'expires_at',
        'email_sent',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'provider_invitation_id' => 'integer',
            'expires_at' => 'datetime',
            'email_sent' => 'boolean',
            'status_checked_at' => 'datetime',
            'admin_requested_by_user_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inviter_user_id');
    }

    /**
     * What to write when an invitation reaches a status. One that ended without being accepted
     * drops the administrator choice, so nothing can act on it later.
     *
     * @return array{status: string, admin_requested_by_user_id?: null}
     */
    public static function reaching(string $status): array
    {
        return ['status' => $status, ...(in_array($status, [self::PENDING, self::ACCEPTED], true) ? [] : ['admin_requested_by_user_id' => null])];
    }

    /**
     * Invitations with an administrator choice still to act on, once their recipient accepts and joins.
     *
     * @param  Builder<ProviderInvitation>  $query
     * @return Builder<ProviderInvitation>
     */
    public function scopeAwaitingAdministrator(Builder $query): Builder
    {
        return $query->whereNotNull('admin_requested_by_user_id')->whereNull('admin_outcome')
            ->whereIn('status', [self::PENDING, self::ACCEPTED]);
    }

    /**
     * Pending invitations to an address, which the provider matches without regard to case.
     *
     * @param  Builder<ProviderInvitation>  $query
     * @return Builder<ProviderInvitation>
     */
    public function scopePendingTo(Builder $query, string $provider, string $email): Builder
    {
        return $query->where('oauth_provider', $provider)
            ->where('status', self::PENDING)
            ->whereRaw('lower(email) = ?', [mb_strtolower($email)]);
    }
}
