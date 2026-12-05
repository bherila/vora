<?php

namespace App\Http\Controllers\Auth;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The embedded identity provider's branding stylesheet: its sign-in pages in
 * vora's colours. The provider accepts only stylesheets below its own mount
 * (/{prefix}/branding/…), which is a route here rather than a public/ folder,
 * because a real directory at the mount would shadow the provider's home.
 */
class EmbeddedBrandingController
{
    public const PATH = 'branding/theme-v1.css';

    public function __invoke(): BinaryFileResponse
    {
        return response()->file(resource_path('auth-branding/theme.css'), [
            'Content-Type' => 'text/css; charset=utf-8',
            // Versioned path: a change to the file ships under a new name.
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
