<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class MediaTag extends Model
{
    public const OFFICIAL = 'official';

    public $timestamps = false;

    protected $fillable = ['name', 'slug', 'promoted'];

    protected $hidden = ['pivot'];

    protected function casts(): array
    {
        return ['promoted' => 'boolean'];
    }

    /** @return BelongsToMany<Media, $this> */
    public function media(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, 'media_tag_assignments');
    }
}
