<?php

namespace App\Models;

use App\Enums\MediaDerivativeKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An administrator's rebuild of one media derivative (docs/media/thumbnail-rebuild.md).
 *
 * `started` → `uploading` (a PUT URL was signed) → `completed`, or `failed`
 * (refused, with `error`). Rows left started or uploading are abandoned and
 * their object is deleted by `media:prune-orphans`. Internal: never sent to
 * anyone but the administrator who started it, and then only its ulid.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $media_id
 * @property int|null $user_id
 * @property MediaDerivativeKind $kind
 * @property string $disk
 * @property string $object_key
 * @property string|null $reviewed_key
 * @property string $source_key
 * @property string|null $expected_working_key
 * @property string|null $expected_reviewed_key
 * @property string $expected_moderation_status
 * @property list<string>|null $issues
 * @property int|null $size_bytes
 * @property string $status
 * @property string|null $error
 */
class MediaDerivativeRebuild extends Model
{
    public const STATUS_STARTED = 'started';

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /** Still able to complete: its object may exist and is not yet in use. */
    public const OPEN_STATUSES = [self::STATUS_STARTED, self::STATUS_UPLOADING];

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MediaDerivativeKind::class,
            'issues' => 'array',
            'size_bytes' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
