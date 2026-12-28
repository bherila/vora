<?php

namespace App\Models;

use App\Services\Auth\ProviderAccounts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A provider identity whose account an administrator purged. Sign-in creates
 * no account for it until an administrator deletes this row
 * ({@see ProviderAccounts::newAccountAttributes()}).
 *
 * Only an admin purge records one. Self-deletion and a deletion at the
 * provider soft-delete the account, whose row keeps holding the subject.
 *
 * @property int $id
 * @property string $oauth_provider
 * @property string $oauth_subject
 * @property int|null $purged_user_id
 * @property int|null $refused_by_user_id
 */
class RefusedSignIn extends Model
{
    protected $fillable = ['oauth_provider', 'oauth_subject', 'purged_user_id', 'refused_by_user_id'];

    protected function casts(): array
    {
        return [
            'purged_user_id' => 'integer',
            'refused_by_user_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function refusedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refused_by_user_id');
    }

    /** Whether sign-in is refused for any of these subjects at the provider. */
    public static function refuses(string $provider, string ...$subjects): bool
    {
        return self::query()->where('oauth_provider', $provider)->whereIn('oauth_subject', $subjects)->exists();
    }

    /**
     * Refuse sign-in for the identity a purged account was bound to. An
     * account never bound to the provider has none to refuse.
     */
    public static function recordFor(User $purged, User $admin): ?self
    {
        if (! is_string($purged->oauth_provider) || $purged->oauth_provider === ''
            || ! is_string($purged->oauth_subject) || $purged->oauth_subject === '') {
            return null;
        }

        return self::query()->updateOrCreate(
            ['oauth_provider' => $purged->oauth_provider, 'oauth_subject' => $purged->oauth_subject],
            ['purged_user_id' => $purged->id, 'refused_by_user_id' => $admin->id],
        );
    }
}
