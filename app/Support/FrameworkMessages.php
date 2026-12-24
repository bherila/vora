<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel answers a refused JSON request with its own English sentence, which
 * pages show as is. Ours are translated where they are written.
 */
final class FrameworkMessages
{
    public static function translate(Response $response): Response
    {
        if (! $response instanceof JsonResponse || app()->getLocale() === 'en') {
            return $response;
        }
        $data = $response->getData(true);
        $message = is_array($data) ? match ($data['message'] ?? null) {
            'Unauthenticated.' => __('Unauthenticated.'),
            'This action is unauthorized.' => __('This action is unauthorized.'),
            'Too Many Attempts.' => __('Too Many Attempts.'),
            'CSRF token mismatch.' => __('CSRF token mismatch.'),
            'Service Unavailable' => __('Service Unavailable'),
            'Server Error' => __('Server Error'),
            default => null,
        } : null;

        return $message === null ? $response : $response->setData([...$data, 'message' => $message]);
    }
}
