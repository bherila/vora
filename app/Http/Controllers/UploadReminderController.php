<?php

namespace App\Http\Controllers;

use App\Http\Requests\Uploads\UploadReminderDeviceRequest;
use App\Http\Requests\Uploads\UploadReminderSignalRequest;
use App\Services\Uploads\UploadReminders;
use Illuminate\Http\JsonResponse;

/**
 * Opt-in reminders for interrupted uploads (docs/media/upload-draft-review.md):
 * the per-device choice, and the page's coalesced transfer report.
 */
class UploadReminderController extends Controller
{
    public function __construct(private readonly UploadReminders $reminders) {}

    /** Whether this device is the caller's and has upload reminders on. */
    public function show(UploadReminderDeviceRequest $request): JsonResponse
    {
        $endpoint = $request->endpoint();
        $device = $endpoint === null ? null : $this->reminders->device($request->user(), $endpoint);

        return response()->json([
            'success' => true,
            'data' => [
                'public_key' => config('webpush.vapid.public_key'),
                'endpoint_registered' => $device !== null,
                'enabled' => $device?->upload_reminders_at !== null,
                'delay_minutes' => $this->reminders->delayMinutes(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(UploadReminderDeviceRequest $request): JsonResponse
    {
        $enabled = $this->reminders->setOptIn($request->user(), (string) $request->endpoint(), $request->boolean('enabled'));
        if ($enabled === null) {
            return response()->json(['success' => false, 'message' => __('Turn on notifications for this device first.')], 404);
        }

        return response()->json(['success' => true, 'data' => ['enabled' => $enabled]]);
    }

    public function signal(UploadReminderSignalRequest $request, string $batch): JsonResponse
    {
        $tracking = $this->reminders->signal(
            $request->user(),
            $batch,
            $request->report(),
            $this->reminders->sessionKey($request->hasSession() ? $request->session()->getId() : null),
        );

        return response()->json(['success' => true, 'data' => ['tracking' => $tracking]]);
    }
}
