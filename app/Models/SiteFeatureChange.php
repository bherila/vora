<?php

namespace App\Models;

use App\Services\SiteFeatureChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One saved change to the site features or preferences: who made it, from
 * where, and each value before and after. Append-only; written by
 * {@see SiteFeatureChanges} in the same transaction as the
 * change itself.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int $revision
 * @property string $source
 * @property list<array{kind: string, key: string, from: bool|string|null, to: bool|string}> $changes
 * @property Carbon $created_at
 */
class SiteFeatureChange extends Model
{
    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_CONSOLE = 'console';

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'revision', 'source', 'changes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * The admin who made the change; null for the command line or once that
     * account is erased.
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
