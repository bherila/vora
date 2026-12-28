<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * One link that many guests can use to join an Event (docs/event-instances.md, "Guest links"). It
 * is an invite code at the identity provider, which counts its uses and decides whether it works.
 *
 * @property int $id
 * @property int $event_id
 * @property string $oauth_provider
 * @property int $provider_code_id
 * @property string|null $code
 * @property bool $active
 * @property int $max_uses
 * @property int $uses
 * @property Carbon $expires_at
 */
class EventGuestLink extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['code', 'code_hash'];

    protected function casts(): array
    {
        return ['provider_code_id' => 'integer', 'code' => 'encrypted', 'active' => 'boolean',
            'max_uses' => 'integer', 'uses' => 'integer', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Links not known to be over.
     *
     * @param  Builder<EventGuestLink>  $query
     */
    public function scopeWorking(Builder $query): void
    {
        $query->where('active', true)->where('expires_at', '>', now());
    }

    /** Whether guests can still join with it, as far as is known here. */
    public function works(): bool
    {
        return $this->active && $this->code !== null && $this->expires_at->isFuture();
    }

    public function full(): bool
    {
        return $this->uses >= $this->max_uses;
    }

    /** Nobody more can join with it. */
    public function end(): void
    {
        $this->forceFill(['active' => false, 'code' => null])->save();
    }

    /** Case, dashes and spaces do not matter, as at the provider. */
    public static function hash(#[SensitiveParameter] string $code): string
    {
        return hash('sha256', 'event-guest-link:'.strtoupper((string) preg_replace('/[\s-]+/', '', $code)));
    }
}
