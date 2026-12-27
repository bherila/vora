<?php

namespace App\Http\Requests\Admin;

use App\Enums\SiteFeature;
use App\Enums\SitePreference;
use App\Services\SettingsService;
use App\Support\SiteFeatureDependencies;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One save on Admin → Features: allowlisted feature switches and preference
 * values, plus the revision the page loaded. The complete proposed
 * configuration is checked here so a refusal can explain itself; nothing is
 * ever switched on to satisfy a dependency.
 */
class UpdateSiteFeaturesRequest extends FormRequest
{
    /** Revisions are counters well inside a signed 32-bit integer. */
    private const MAX_REVISION = 2_147_483_647;

    public function authorize(): bool
    {
        return Gate::allows('admin-only');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $features = array_map(static fn (SiteFeature $feature): string => $feature->value, SiteFeature::cases());
        $preferences = array_map(static fn (SitePreference $preference): string => $preference->value, SitePreference::cases());
        $rules = [
            'revision' => ['required', 'integer', 'min:0', 'max:'.self::MAX_REVISION],
            'features' => ['present', 'array:'.implode(',', $features), 'max:'.count($features)],
            'preferences' => ['present', 'array:'.implode(',', $preferences), 'max:'.count($preferences)],
        ];
        foreach (SiteFeature::cases() as $feature) {
            $rules['features.'.$feature->value] = ['sometimes', 'boolean'];
        }
        foreach (SitePreference::cases() as $preference) {
            $rules['preferences.'.$preference->value] = ['sometimes', 'string', Rule::in($preference->options())];
        }

        return $rules;
    }

    /** @return array<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // Validate against the stored state, not a cached copy.
            app(SettingsService::class)->forget(SiteFeatures::SETTING_KEY);
            $site = app(SiteFeatures::class);
            $site->forgetMemo();
            $proposed = array_replace($site->all(), self::booleans($this->input('features', [])));
            foreach (app(SiteFeatureDependencies::class)->unmet($proposed) as $key => $missing) {
                $validator->errors()->add('features.'.$key, SiteFeatureDependencies::explain(SiteFeature::from($key), $missing));
            }
            // A newly chosen value must be one that can take effect. A value
            // kept from before may wait for its feature to come back.
            $current = $site->preferences();
            foreach (self::strings($this->input('preferences', [])) as $key => $value) {
                $preference = SitePreference::from($key);
                $needs = $preference->optionRequires($value);
                if ($value !== $current[$key] && $needs !== null && ($proposed[$needs->value] ?? false) !== true) {
                    $validator->errors()->add('preferences.'.$key, __(':option needs :required. Turn on :required or choose another option.', ['option' => $preference->optionLabel($value), 'required' => $needs->label()]));
                }
            }
        }];
    }

    /** @return array<string, bool> */
    public function features(): array
    {
        return self::booleans($this->validated('features', []));
    }

    /** @return array<string, string> */
    public function preferences(): array
    {
        return self::strings($this->validated('preferences', []));
    }

    public function revision(): int
    {
        return (int) $this->validated('revision');
    }

    /** @return array<string, bool> */
    private static function booleans(mixed $input): array
    {
        $values = [];
        foreach (is_array($input) ? $input : [] as $key => $value) {
            $values[(string) $key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return $values;
    }

    /** @return array<string, string> */
    private static function strings(mixed $input): array
    {
        $values = [];
        foreach (is_array($input) ? $input : [] as $key => $value) {
            $values[(string) $key] = is_scalar($value) ? (string) $value : '';
        }

        return $values;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'features.array' => __('Unknown feature.'),
            'preferences.array' => __('Unknown site preference.'),
        ];
    }
}
