<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-in person's saved language wins over this browser's. The cookie
 * follows it, so the sign-in pages and signed-out pages keep the same language.
 */
class UseAccountLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $saved = $user instanceof User ? Locales::match($user->locale) : null;
        if ($saved !== null) {
            app()->setLocale($saved);
            if ($request->cookies->get(Locales::COOKIE) !== Locales::htmlLang($saved)) {
                Locales::remember($saved);
            }
        }

        return $next($request);
    }
}
