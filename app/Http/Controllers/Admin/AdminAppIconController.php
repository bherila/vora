<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAppIconRequest;
use App\Http\Requests\Admin\UpdateAppShortNameRequest;
use App\Services\Admin\AdminActivityLog;
use App\Services\Branding\AppIcon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class AdminAppIconController extends Controller
{
    public function index(): View
    {
        return view('admin.app-icon');
    }

    public function show(AppIcon $icon): JsonResponse
    {
        return $this->payload($icon);
    }

    public function store(UpdateAppIconRequest $request, AppIcon $icon): JsonResponse
    {
        try {
            $icon->store((string) $request->file('icon')?->get());
            app(AdminActivityLog::class)->record($request, AdminActivityLog::APP_ICON_CHANGED, null, ['change' => 'icon_uploaded']);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage(), 'errors' => ['icon' => [$exception->getMessage()]]], 422);
        }

        return $this->payload($icon);
    }

    public function updateShortName(UpdateAppShortNameRequest $request, AppIcon $icon): JsonResponse
    {
        $icon->setShortName($request->validated('short_name'));
        app(AdminActivityLog::class)->record($request, AdminActivityLog::APP_ICON_CHANGED, null, ['change' => 'short_name']);

        return $this->payload($icon);
    }

    public function destroy(Request $request, AppIcon $icon): JsonResponse
    {
        $icon->remove();
        app(AdminActivityLog::class)->record($request, AdminActivityLog::APP_ICON_CHANGED, null, ['change' => 'icon_removed']);

        return $this->payload($icon);
    }

    private function payload(AppIcon $icon): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'app_name' => (string) config('app.name'),
                'short_name' => $icon->shortName(),
                'icon_url' => $icon->url('icon-512'),
                'apple_touch_icon_url' => $icon->url('apple-touch-icon'),
            ],
        ]);
    }
}
