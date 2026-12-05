<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use BWH\Auth\OAuth\OAuthClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * /login sends the person to the identity provider (external or embedded),
 * which owns passwords, passkeys and email codes. When the provider is
 * unreachable, an operator signs an administrator in with a single-use link
 * issued on the application host (`php artisan bherila-auth:sign-in-link`).
 */
class LoginController extends Controller
{
    public function show(Request $request, OAuthClient $oauth): RedirectResponse
    {
        return $oauth->redirect($request);
    }
}
