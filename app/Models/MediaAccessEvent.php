<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One view, play or download of a media item, for admins. Pruned after
 * config('media.access_log.retention_days').
 *
 * @property int $id
 * @property int $media_id
 * @property int|null $user_id
 * @property string $kind
 * @property int|null $bytes_sent
 * @property bool|null $completed
 */
class MediaAccessEvent extends Model
{
    protected $fillable = ['media_id', 'user_id', 'kind', 'day', 'dedupe_key', 'bytes_sent', 'completed'];

    protected function casts(): array
    {
        return ['day' => 'date', 'bytes_sent' => 'integer', 'completed' => 'boolean'];
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
