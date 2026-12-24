<?php

namespace App\Http\Controllers;

use App\Services\Auth\InviteLinkService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page an invite link opens. It says who is inviting and hands the visitor to the identity
 * provider, which checks the link again, proves their email address and admits them. Opening the
 * page changes nothing, so a message app's link preview cannot use the link up.
 */
class JoinController extends Controller
{
    /** The code in the URL must not leak onward. */
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __invoke(Request $request, InviteLinkService $links, string $code): Response
    {
        $link = $links->usable($code);
        $inviter = $link?->inviter;

        return response()->view('auth.join', [
            'inviter' => $inviter === null ? null : ($inviter->display_name ?: $inviter->name),
            'providerUrl' => $link?->provider_url,
            'expiresAt' => $link?->expires_at,
            'signedIn' => $request->user() !== null,
        ], $link === null ? 404 : 200, self::PRIVATE_HEADERS);
    }
}
