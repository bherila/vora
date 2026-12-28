<?php

namespace App\Services\Admin;

use App\Models\User;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\Support\ClientIp;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Records what an administrator (or, for a guest list, an Event's host) changed, in the same audit table as sign-in
 * events (Admin → Sign-in & admin activity). Rows are written whether or not
 * auth event logging is turned on, because these are changes to people's
 * accounts and to the site, not sign-in telemetry.
 *
 * Details hold only identifiers, names of settings and their scalar values:
 * never free text an administrator typed (ban reasons, notes), page bodies, or
 * a person's birth date. The admin page shows them through an allowlist.
 */
final class AdminActivityLog
{
    public const ACCOUNT_APPROVED = 'admin_account_approved';

    public const ACCOUNT_UPDATED = 'admin_account_updated';

    public const ACCOUNT_BANNED = 'admin_account_banned';

    public const ACCOUNT_UNBANNED = 'admin_account_unbanned';

    public const LEGAL_HOLD_PLACED = 'admin_legal_hold_placed';

    public const LEGAL_HOLD_RELEASED = 'admin_legal_hold_released';

    public const RESTRICTION_ADDED = 'admin_restriction_added';

    public const RESTRICTION_LIFTED = 'admin_restriction_lifted';

    public const APPEAL_UPHELD = 'admin_appeal_upheld';

    public const INVITES_ISSUED = 'admin_invites_issued';

    public const INVITES_ISSUED_TO_ALL = 'admin_invites_issued_to_all';

    public const ACCOUNT_PURGED = 'admin_account_purged';

    public const ACCOUNT_RESTORED = 'admin_account_restored';

    public const REFUSED_SIGN_IN_LIFTED = 'admin_refused_sign_in_lifted';

    public const EVENT_ACCESS_CHANGED = 'admin_event_access_changed';

    public const EVENT_HOST_CHANGED = 'admin_event_host_changed';

    public const GUEST_LINK_MADE = 'admin_guest_link_made';

    public const GUEST_LINK_TURNED_OFF = 'admin_guest_link_turned_off';

    public const REPORT_ACTED = 'admin_report_acted';

    public const CONTENT_RESTORED = 'admin_content_restored';

    public const CONTENT_DELETED = 'admin_content_deleted';

    public const STATIC_PAGE_SAVED = 'admin_static_page_saved';

    public const DEFAULT_PAGES_ADDED = 'admin_default_pages_added';

    public const APP_ICON_CHANGED = 'admin_app_icon_changed';

    public const STORAGE_DEFAULT_CHANGED = 'admin_storage_default_changed';

    /**
     * @param  User|null  $subject  the account acted on, when there is one
     * @param  array<string, scalar|list<scalar>|array<string, scalar|null>|null>  $details
     */
    public function record(Request $request, string $event, ?User $subject, array $details = []): void
    {
        $actor = $request->user();
        $audit = AuthAuditLog::create([
            'user_id' => $subject?->id,
            'acting_user_id' => $actor instanceof User ? $actor->id : null,
            'email' => $subject?->email,
            'event' => $event,
            'auth_method' => 'admin',
            'succeeded' => true,
            'ip_address' => ClientIp::resolve($request),
            'user_agent' => $request->userAgent(),
            'metadata' => $details === [] ? null : ['admin' => $details],
        ]);
        if (! $audit->exists) {
            throw new RuntimeException('Admin activity was not recorded.');
        }
    }

    /**
     * A permanent deletion keeps no contact detail of the person: the row is
     * kept by ID only, and the account link clears when the account goes.
     */
    public function recordPurge(Request $request, int $purgedUserId, bool $refusedSignIn): void
    {
        $actor = $request->user();
        $audit = AuthAuditLog::create([
            'user_id' => null,
            'acting_user_id' => $actor instanceof User ? $actor->id : null,
            'email' => null,
            'event' => self::ACCOUNT_PURGED,
            'auth_method' => 'admin',
            'succeeded' => true,
            'ip_address' => ClientIp::resolve($request),
            'user_agent' => $request->userAgent(),
            'metadata' => ['admin' => ['purged_user_id' => $purgedUserId, 'sign_in_refused' => $refusedSignIn]],
        ]);
        if (! $audit->exists) {
            throw new RuntimeException('Admin activity was not recorded.');
        }
    }
}
