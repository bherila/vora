<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A derivative rebuild step that was refused (docs/media/thumbnail-rebuild.md).
 * Rendered as JSON with a stable `code` the admin page shows per item: 409
 * when the media or rebuild moved on, 422 when the request or upload is wrong.
 */
final class MediaDerivativeRebuildRefused extends RuntimeException
{
    private const MESSAGES = [
        'unavailable' => 'This media is deleted or its upload never finished.',
        'rejected' => 'Rejected media is never rebuilt.',
        'chosen_poster' => 'The owner chose this poster from a moment; it is never replaced.',
        'needs_transcoder' => 'Video posters cannot be rebuilt in the browser; they need the transcoder.',
        'review_snapshot' => 'A copy made for review would be published as is; review the item instead.',
        'stale' => 'The media changed since this rebuild started (review, another rebuild, or deletion). Scan again.',
        'closed' => 'This rebuild is already finished.',
        'not_uploaded' => 'Nothing was uploaded for this rebuild.',
        'upload_missing' => 'The uploaded file was not found in storage.',
        'too_large' => 'The file is larger than this derivative allows.',
        'size_mismatch' => 'The uploaded file is not the size that was signed.',
        'not_jpeg' => 'The uploaded file is not a JPEG image.',
        'too_large_dimensions' => 'The image is larger than this derivative allows.',
        'copy_failed' => 'The reviewed copy could not be made. Try again.',
        'abandoned' => 'This rebuild was never finished.',
    ];

    private const CONFLICTS = ['stale', 'closed'];

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'The rebuild was refused.');
    }

    public function status(): int
    {
        return in_array($this->reason, self::CONFLICTS, true) ? 409 : 422;
    }

    /** An expected refusal answered to the administrator, not an error to log. */
    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $this->reason, 'message' => $this->getMessage()], $this->status());
    }
}
