<?php

namespace App\Models;

use BWH\Auth\Invitations\HasInviteLink;
use BWH\Auth\Invitations\StoredInviteLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A link someone made to invite one person here (docs/provider-invites.md, "Invite links"). The
 * identity provider decides whether it still works; `status` is what it last said.
 *
 * @property int $id
 * @property string $oauth_provider
 * @property int $provider_link_id
 * @property int $inviter_user_id
 * @property string|null $code
 * @property string|null $provider_url
 * @property string $status
 * @property Carbon $expires_at
 * @property Carbon|null $status_checked_at
 */
class InviteLink extends Model implements StoredInviteLink
{
    use HasInviteLink;

    public const ACTIVE = 'active';

    public const USED = 'used';

    public const REVOKED = 'revoked';

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inviter_user_id');
    }
}
