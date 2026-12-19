<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A public, read-only link to one gallery item. See ShareLinkService for
 * who may create, see and revoke one, and what each visit re-checks.
 *
 * @property int $id
 * @property string $ulid
 * @property int $media_id
 * @property int $created_by_user_id
 * @property string $token_hash
 * @property string $token
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by_user_id
 * @property bool $include_preview
 * @property bool $include_live
 * @property int $view_count
 * @property Carbon|null $last_viewed_at
 */
class MediaShareLink extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['token', 'token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'view_count' => 'integer',
            'include_live' => 'boolean',
            'include_preview' => 'boolean',
        ];
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id')->withTrashed();
    }

    /**
     * Links that have not been revoked and have not expired. A visit also
     * re-checks the item and its creator (ShareLinkService::isUsable).
     *
     * @param  Builder<MediaShareLink>  $query
     * @return Builder<MediaShareLink>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && ! $this->isExpired();
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
