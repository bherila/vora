<?php

namespace App\Http\Middleware;

use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers in the visitor's language. Runs on every request, so pages outside
 * the web group (an unknown address, a server error) are translated too.
 * UseAccountLocale then applies a signed-in person's saved choice.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(Locales::forVisitor($request));

        $response = $next($request);
        if (! $response->headers->has('Content-Language') && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            $response->headers->set('Content-Language', Locales::htmlLang());
            $response->setVary(['Accept-Language', 'Cookie'], false);
        }

        return $response;
    }
}
