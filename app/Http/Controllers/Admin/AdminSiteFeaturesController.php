<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SiteFeature;
use App\Enums\SitePreference;
use App\Exceptions\SiteFeaturesConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSiteFeaturesRequest;
use App\Models\SiteFeatureChange;
use App\Services\SiteFeatureChanges;
use App\Support\SiteFeatureDependencies;
use App\Support\SiteFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Admin → Features: which site-wide features are on, the site preferences,
 * and recent changes. Every save names the revision it was based on, so a
 * newer change is never overwritten, and is audited with its author.
 */
class AdminSiteFeaturesController extends Controller
{
    // SiteFeatures is scoped to one request and memoizes what it read, and
    // the router keeps a controller instance once built. Services are
    // therefore resolved per call, never held by the controller, so a
    // long-lived worker cannot answer with an earlier request's state.

    public function index(): View
    {
        return view('admin.features');
    }

    public function show(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->state()]);
    }

    public function update(UpdateSiteFeaturesRequest $request, SiteFeatureChanges $changes): JsonResponse
    {
        try {
            $change = $changes->apply(
                $request->features(),
                $request->preferences(),
                $request->revision(),
                $request->user(),
                SiteFeatureChange::SOURCE_ADMIN,
            );
        } catch (SiteFeaturesConflict $conflict) {
            return response()->json([
                'success' => false,
                'message' => __('Someone else changed these settings after you opened this page. Reload to see their changes, then make yours again.'),
                'data' => $this->state(),
            ], 409);
        } catch (InvalidArgumentException $invalid) {
            return response()->json([
                'success' => false,
                'message' => $invalid->getMessage(),
                'errors' => ['features' => [$invalid->getMessage()]],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $change === null ? __('Nothing changed.') : __('Saved. Changes apply on everyone’s next page load.'),
            'data' => $this->state(),
        ]);
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $features = app(SiteFeatures::class);
        $changes = app(SiteFeatureChanges::class);
        $dependencies = app(SiteFeatureDependencies::class);
        $enabled = $features->all();
        $preferences = $features->preferences();

        return [
            'revision' => $features->revision(),
            'saved' => $features->isSaved(),
            'features' => array_map(fn (SiteFeature $feature): array => [
                'key' => $feature->value,
                'label' => $feature->label(),
                'description' => $feature->description(),
                'pages' => $feature->pages(),
                'enabled' => $enabled[$feature->value],
                'requires' => array_map(static fn (SiteFeature $required): string => $required->value, $dependencies->requires($feature)),
            ], SiteFeature::cases()),
            'preferences' => array_map(static fn (SitePreference $preference): array => [
                'key' => $preference->value,
                'label' => $preference->label(),
                'description' => $preference->description(),
                'feature' => $preference->feature()?->value,
                'value' => $preferences[$preference->value],
                'options' => array_map(static fn (string $option): array => [
                    'value' => $option,
                    'label' => $preference->optionLabel($option),
                    'requires' => $preference->optionRequires($option)?->value,
                    'notice' => $preference->optionNotice($option),
                ], $preference->options()),
            ], SitePreference::cases()),
            'changes' => $changes->recent()->map(fn (SiteFeatureChange $change): array => SiteFeatureChanges::present($change))->values()->all(),
        ];
    }
}
