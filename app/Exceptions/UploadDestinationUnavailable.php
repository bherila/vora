<?php

namespace App\Exceptions;

use App\Enums\SiteFeature;
use App\Support\InstanceFeatures;
use App\Support\Locales;
use App\Support\SiteFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An upload destination whose feature was turned off, possibly while files
 * were on their way. Distinguishable from a missing or hidden destination
 * (404) by its `code`, so the upload page and the background worker pause
 * that destination's action and explain the choices, never sending the files
 * anywhere else. The files already uploaded stay private, unsubmitted drafts.
 * A feature being off is not a secret, so naming it leaks nothing.
 */
final class UploadDestinationUnavailable extends HttpException
{
    public const CODE = 'destination_unavailable';

    public function __construct(public readonly SiteFeature $feature)
    {
        parent::__construct(403, self::describe($feature));
    }

    /** Refuse unless $feature is on. */
    public static function unless(SiteFeature $feature): void
    {
        if (! InstanceFeatures::enabled($feature)) {
            throw new self($feature);
        }
    }

    public static function describe(SiteFeature $feature): string
    {
        $where = match ($feature) {
            SiteFeature::Events => __('Events are turned off on this site, so files can’t be added to an Event right now.'),
            SiteFeature::Galleries => __('Personal galleries are turned off on this site, so files can’t be posted to your profile right now.'),
            SiteFeature::Library => __(':library is turned off on this site, so files can’t be added to it right now.', ['library' => Str::ucfirst(app(SiteFeatures::class)->yourLibrary())]),
            default => __(':feature is turned off on this site.', ['feature' => $feature->label()]),
        };

        return Locales::sentences($where, __('Files already uploaded stay private in Your media and are not shared. You can keep them there, choose another place yourself, or remove them.'));
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => self::CODE,
            'feature' => $this->feature->value,
            'message' => $this->getMessage(),
        ], $this->getStatusCode());
    }
}
