<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * A link someone made to invite one person here (docs/provider-invites.md, "Invite links"). The
 * identity provider decides whether it still works; `status` is what it last said.
 *
 * @property int $id
 * @property string $oauth_provider
 * @property int $provider_link_id
 * @property int $inviter_user_id
 * @property string $code_hash
 * @property string|null $code
 * @property string|null $provider_url
 * @property string $status
 * @property Carbon $expires_at
 * @property Carbon|null $status_checked_at
 */
class InviteLink extends Model
{
    public const ACTIVE = 'active';

    public const USED = 'used';

    public const REVOKED = 'revoked';

    public const EXPIRED = 'expired';

    /** @var list<string> */
    protected $fillable = ['oauth_provider', 'provider_link_id', 'inviter_user_id', 'code_hash', 'code', 'provider_url', 'status', 'expires_at', 'status_checked_at'];

    /** @var list<string> */
    protected $hidden = ['code_hash', 'code', 'provider_url'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'provider_link_id' => 'integer',
            'inviter_user_id' => 'integer',
            'code' => 'encrypted',
            'provider_url' => 'encrypted',
            'expires_at' => 'datetime',
            'status_checked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inviter_user_id');
    }

    /** Case, dashes and spaces do not matter, as at the provider. */
    public static function hash(#[SensitiveParameter] string $code): string
    {
        return hash('sha256', 'invite-link:'.strtoupper((string) preg_replace('/[\s-]+/', '', $code)));
    }

    /**
     * @param  Builder<InviteLink>  $query
     * @return Builder<InviteLink>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::ACTIVE);
    }

    public function currentStatus(): string
    {
        return $this->status === self::ACTIVE && $this->expires_at->isPast() ? self::EXPIRED : $this->status;
    }

    /** Record how the link stands. One that is over needs neither its code nor its address again. */
    public function record(string $status): void
    {
        $this->forceFill([
            'status' => $status,
            'status_checked_at' => now(),
            ...($status === self::ACTIVE ? [] : ['code' => null, 'provider_url' => null]),
        ])->save();
    }
}
