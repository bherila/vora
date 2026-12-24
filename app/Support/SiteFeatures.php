<?php

namespace App\Support;

use App\Enums\SiteFeature;
use App\Enums\SitePreference;
use App\Exceptions\SiteFeatureRequirementsUnmet;
use App\Exceptions\SiteFeaturesConflict;
use App\Services\SettingsService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use JsonException;

/**
 * The one source of site-wide feature state for pages, APIs, Blade, the
 * browser bootstrap, jobs and notifications.
 *
 * Precedence, per key: a saved choice (one `settings` row, written atomically)
 * wins; otherwise the deployment default from `config/instance.php`, where a
 * `MODULE_<NAME>_ENABLED` override wins over the `APP_PROFILE` default. The
 * signed-in home, until saved, follows the enabled features as it always has.
 *
 * Bound as a scoped instance: a request or queued job reads the saved row at
 * most once (no per-item lookups), and the queue worker forgets it before the
 * next job. The row is cached for at most {@see CACHE_SECONDS}; writes
 * invalidate the cache after they commit, so other workers normally see a
 * change on their next request or job, and at worst after that bound.
 *
 * @phpstan-type Conflict array{feature: string, requires: string, message: string}
 */
final class SiteFeatures
{
    public const SETTING_KEY = 'site_features';

    /**
     * Bump with an {@see upgradeSaved()} step when saved keys are renamed or
     * split. 2: `community` became `feed` and `explore`, and `profiles`
     * became `galleries` and `following`.
     */
    public const SCHEMA = 2;

    /**
     * Keys a schema 1 release reads, written beside the current ones so a
     * rollback to it keeps every surface the admin turned off, off: each is
     * on only when every key split from it is on.
     */
    private const LEGACY_KEYS = [
        'community' => [SiteFeature::Feed, SiteFeature::Explore],
        'profiles' => [SiteFeature::Galleries, SiteFeature::Following],
    ];

    public const CACHE_SECONDS = 60;

    /** @var array{revision: int, features: array<string, bool>, preferences: array<string, string>}|null */
    private ?array $saved = null;

    private bool $loaded = false;

    public function __construct(private SettingsService $settings) {}

    public function enabled(SiteFeature|string $feature): bool
    {
        $key = $feature instanceof SiteFeature ? $feature->value : self::feature($feature)->value;

        return $this->saved()['features'][$key] ?? $this->deploymentFeature($key);
    }

    /** @return array<string, bool> every feature by key, in allowlist order */
    public function all(): array
    {
        $features = [];
        foreach (SiteFeature::cases() as $feature) {
            $features[$feature->value] = $this->enabled($feature);
        }

        return $features;
    }

    public function preference(SitePreference $preference): string
    {
        $saved = $this->saved()['preferences'][$preference->value] ?? null;

        return $saved ?? $this->deploymentPreference($preference);
    }

    /** @return array<string, string> */
    public function preferences(): array
    {
        $preferences = [];
        foreach (SitePreference::cases() as $preference) {
            $preferences[$preference->value] = $this->preference($preference);
        }

        return $preferences;
    }

    /** Whether every account may use the Library, not only those an admin enabled. */
    public function libraryForEveryone(): bool
    {
        return $this->preference(SitePreference::LibraryAccess) === 'everyone';
    }

    /**
     * What pages call each person's Library, in menus, headings and buttons:
     * "Library" or "My collection". The browser's libraryTerms() matches.
     */
    public function libraryName(): string
    {
        return SitePreference::LibraryName->optionLabel($this->preference(SitePreference::LibraryName));
    }

    /** The viewer's own Library mid-sentence: "your Library" or "My collection". */
    public function yourLibrary(): string
    {
        return $this->preference(SitePreference::LibraryName) === 'my_collection' ? __('My collection') : __('your Library');
    }

    /** Where a signed-in account starts; a chosen home whose feature is off falls back. */
    public function homePath(): string
    {
        $home = $this->preference(SitePreference::SignedInHome);
        if (! $this->homeAvailable($home)) {
            $home = $this->derivedHome();
        }

        return match ($home) {
            'events' => '/events',
            'feed' => '/feed',
            default => '/user/settings',
        };
    }

    /** Whether a signed-out visitor gets the Event welcome; with Events off they get the Home page. */
    public function showsEventWelcome(): bool
    {
        return $this->preference(SitePreference::GuestHome) === 'event_welcome'
            && $this->optionAvailable(SitePreference::GuestHome, 'event_welcome');
    }

    /** Whether a preference value can take effect now: the feature it needs, if any, is on. */
    public function optionAvailable(SitePreference $preference, string $option): bool
    {
        $feature = $preference->optionRequires($option);

        return $feature === null || $this->enabled($feature);
    }

    /**
     * What the browser receives in the layout's initial data; `instance.ts`
     * reads it. The deployment profile is not part of it.
     *
     * @return array{modules: array<string, bool>, preferences: array<string, string>, home_path: string}
     */
    public function bootstrap(): array
    {
        return ['modules' => $this->all(), 'preferences' => $this->preferences(), 'home_path' => $this->homePath()];
    }

    public function isSaved(): bool
    {
        return $this->saved() !== null;
    }

    /** 0 until something is saved; every write increments it. */
    public function revision(): int
    {
        return $this->saved()['revision'] ?? 0;
    }

    /**
     * Save this installation's current effective state, deployment defaults
     * and overrides included, unless a state is already saved. Never changes a
     * saved choice, so running it again, or on every deployment, is harmless.
     *
     * @return bool whether this call saved the state
     */
    public function initialize(): bool
    {
        $this->forgetMemo();
        if ($this->settings->getUncached(self::SETTING_KEY) !== null) {
            return false;
        }
        $state = ['features' => $this->all(), 'preferences' => $this->preferences()];
        $saved = $this->settings->compareAndSet(self::SETTING_KEY, null, self::encode(1, $state['features'], $state['preferences']));
        $this->forgetMemo();

        return $saved;
    }

    /**
     * Change features and preferences together. Keys not given keep their
     * current effective value, and the complete result is validated and saved
     * as one row, so a partial change also pins every other current value.
     *
     * @param  array<string, bool>  $features
     * @param  array<string, string>  $preferences
     *
     * @throws SiteFeatureRequirementsUnmet when a feature would be on without one it needs
     * @throws InvalidArgumentException for an unknown key or a wrong value
     * @throws SiteFeaturesConflict when the saved state is no longer $expectedRevision
     */
    public function save(array $features, array $preferences, int $expectedRevision): void
    {
        $raw = $this->settings->getUncached(self::SETTING_KEY);
        $current = $raw === null ? null : self::decode($raw);
        if (($current['revision'] ?? 0) !== $expectedRevision) {
            throw new SiteFeaturesConflict;
        }

        $this->forgetMemo();
        $this->saved = $current;
        $this->loaded = true;
        $next = ['features' => $this->all(), 'preferences' => $this->preferences()];
        foreach ($features as $key => $value) {
            if (! is_bool($value)) {
                throw new InvalidArgumentException('Feature values must be true or false.');
            }
            $next['features'][self::feature($key)->value] = $value;
        }
        foreach ($preferences as $key => $value) {
            $preference = SitePreference::tryFrom($key) ?? throw new InvalidArgumentException('Unknown site preference.');
            if (! in_array($value, $preference->options(), true)) {
                throw new InvalidArgumentException('Unsupported value for '.$preference->value.'.');
            }
            $next['preferences'][$preference->value] = $value;
        }
        self::validate($next['features']);

        $written = $this->settings->compareAndSet(
            self::SETTING_KEY,
            $raw,
            self::encode($expectedRevision + 1, $next['features'], $next['preferences']),
        );
        $this->forgetMemo();
        if (! $written) {
            throw new SiteFeaturesConflict;
        }
    }

    /** Re-read the saved state on next use (after a write in this process). */
    public function forgetMemo(): void
    {
        $this->saved = null;
        $this->loaded = false;
    }

    public static function feature(string $key): SiteFeature
    {
        return SiteFeature::tryFrom($key) ?? throw new InvalidArgumentException('Unknown site feature.');
    }

    /**
     * Every feature a configuration turns on without one it needs, each with
     * a message naming both resolutions. Nothing is ever resolved for the
     * admin: turning a requirement on could publish content or widen who
     * can find it.
     *
     * @param  array<string, bool>  $features  every feature by key
     * @return list<Conflict>
     */
    public static function conflicts(array $features): array
    {
        $conflicts = [];
        foreach (SiteFeature::cases() as $feature) {
            foreach (($features[$feature->value] ?? false) ? $feature->requires($features['events'] ?? false) : [] as $required) {
                if (! ($features[$required->value] ?? false)) {
                    $conflicts[] = [
                        'feature' => $feature->value,
                        'requires' => $required->value,
                        'message' => Locales::sentences(
                            __(':feature needs :required.', ['feature' => $feature->label(), 'required' => $required->label()]),
                            $feature->requirementReason($required),
                            __('Turn on :required, or turn off :feature.', ['feature' => $feature->label(), 'required' => $required->label()]),
                        ),
                    ];
                }
            }
        }

        return $conflicts;
    }

    /**
     * Requirements the state in effect does not meet. A state saved before a
     * requirement existed keeps working as it did; the next save has to
     * resolve these.
     *
     * @return list<Conflict>
     */
    public function unmetRequirements(): array
    {
        return self::conflicts($this->all());
    }

    /**
     * @param  array<string, bool>  $features
     *
     * @throws SiteFeatureRequirementsUnmet
     */
    private static function validate(array $features): void
    {
        $conflicts = self::conflicts($features);
        if ($conflicts !== []) {
            throw new SiteFeatureRequirementsUnmet($conflicts);
        }
    }

    /** @return array{revision: int, features: array<string, bool>, preferences: array<string, string>}|null */
    private function saved(): ?array
    {
        if (! $this->loaded) {
            $raw = $this->readSaved();
            $this->saved = $raw === null ? null : self::decode($raw);
            $this->loaded = true;
        }

        return $this->saved;
    }

    private function readSaved(): ?string
    {
        try {
            return $this->settings->getFresh(self::SETTING_KEY, self::CACHE_SECONDS);
        } catch (QueryException $exception) {
            // Before the first migration there is nothing saved. Any other
            // failure must not quietly fall back to deployment defaults.
            if (! Schema::hasTable('settings')) {
                return null;
            }
            throw $exception;
        }
    }

    private function deploymentFeature(string $key): bool
    {
        return config('instance.modules.'.$key, false) === true;
    }

    private function deploymentPreference(SitePreference $preference): string
    {
        if ($preference === SitePreference::SignedInHome) {
            return $this->derivedHome();
        }
        $value = config('instance.preferences.'.$preference->value);

        return is_string($value) && in_array($value, $preference->options(), true) ? $value : $preference->fallback();
    }

    /** The signed-in home before anyone chose one: Events, else the feed, else Settings. */
    private function derivedHome(): string
    {
        return $this->enabled(SiteFeature::Events) ? 'events' : ($this->enabled(SiteFeature::Feed) ? 'feed' : 'settings');
    }

    private function homeAvailable(string $home): bool
    {
        return $this->optionAvailable(SitePreference::SignedInHome, $home);
    }

    /**
     * Keep only known keys with valid values: a key this release does not know
     * (written by a newer one before a rollback) is ignored, and a missing one
     * falls back to its deployment default.
     *
     * @return array{revision: int, features: array<string, bool>, preferences: array<string, string>}|null
     */
    private static function decode(string $raw): ?array
    {
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($data)) {
            return null;
        }
        $data = self::upgradeSaved($data);
        $features = [];
        foreach (SiteFeature::cases() as $feature) {
            if (is_bool($data['features'][$feature->value] ?? null)) {
                $features[$feature->value] = $data['features'][$feature->value];
            }
        }
        $preferences = [];
        foreach (SitePreference::cases() as $preference) {
            $value = $data['preferences'][$preference->value] ?? null;
            if (is_string($value) && in_array($value, $preference->options(), true)) {
                $preferences[$preference->value] = $value;
            }
        }

        return ['revision' => is_int($data['revision'] ?? null) ? $data['revision'] : 0, 'features' => $features, 'preferences' => $preferences];
    }

    /**
     * Map a state saved under an older schema onto the current keys, so an
     * installation behaves exactly as it did before the upgrade: each key
     * split from another inherits its saved value. A key the old row did not
     * save stays unsaved and keeps following its deployment default.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function upgradeSaved(array $data): array
    {
        $schema = is_int($data['schema'] ?? null) ? $data['schema'] : 1;
        if ($schema < 2 && is_array($data['features'] ?? null)) {
            foreach (self::LEGACY_KEYS as $legacy => $splits) {
                if (is_bool($data['features'][$legacy] ?? null)) {
                    foreach ($splits as $split) {
                        $data['features'][$split->value] = $data['features'][$legacy];
                    }
                }
            }
        }

        return $data;
    }

    /**
     * @param  array<string, bool>  $features
     * @param  array<string, string>  $preferences
     */
    private static function encode(int $revision, array $features, array $preferences): string
    {
        foreach (self::LEGACY_KEYS as $legacy => $splits) {
            $features[$legacy] = array_reduce($splits, fn (bool $on, SiteFeature $split): bool => $on && $features[$split->value], true);
        }

        return json_encode(['schema' => self::SCHEMA, 'revision' => $revision, 'features' => $features, 'preferences' => $preferences], JSON_THROW_ON_ERROR);
    }
}
