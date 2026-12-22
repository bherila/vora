<?php

namespace App\Models;

use App\Support\HideGraph;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photo, version or video one person hid from their own view
 * ({@see HideGraph}). Nobody else sees it or is told, admins included.
 *
 * @property string $set_ulid
 * @property bool $whole_photo
 */
class MediaHide extends Model
{
    /** @var list<string> */
    protected $fillable = ['set_ulid', 'user_id', 'media_id', 'whole_photo'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['whole_photo' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }
}
