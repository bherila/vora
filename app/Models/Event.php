<?php

namespace App\Models;

use App\Enums\EventOriginalDownloads;
use App\Enums\EventVisibility;
use App\Services\Events\EventAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Event extends Model
{
    protected $fillable = ['name', 'description', 'visibility', 'timezone', 'starts_at', 'ends_at', 'original_downloads', 'discussions_enabled', 'capture_window_hours'];

    protected static function booted(): void
    {
        static::creating(function (Event $event): void {
            $event->ulid ??= (string) Str::ulid();
        });
    }

    protected function casts(): array
    {
        return ['discussions_enabled' => 'boolean', 'visibility' => EventVisibility::class, 'original_downloads' => EventOriginalDownloads::class, 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'capture_window_hours' => 'integer'];
    }

    /** @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_user')->withPivot('is_host');
    }

    /**
     * The guests who run this Event ({@see EventAccess::canManage()}). An
     * Event open to all attendees keeps no guest list, only its hosts.
     *
     * @return BelongsToMany<User, $this>
     */
    public function hosts(): BelongsToMany
    {
        return $this->members()->wherePivot('is_host', true);
    }

    /** @return HasMany<Media, $this> */
    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
