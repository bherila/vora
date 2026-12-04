<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use BWH\Auth\OAuth\OAuthClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * /login sends the person to the identity provider (external or embedded),
 * which owns passwords, passkeys and email codes. Designated operators use
 * the separate emergency sign-in when the provider is unreachable.
 */
class LoginController extends Controller
{
    public function show(Request $request, OAuthClient $oauth): RedirectResponse
    {
        return $oauth->redirect($request);
    }
}
