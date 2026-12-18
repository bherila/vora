<?php

namespace App\Console\Commands;

use App\Enums\SiteFeature;
use App\Exceptions\SiteFeaturesConflict;
use App\Models\SiteFeatureChange;
use App\Services\SiteFeatureChanges;
use App\Support\SiteFeatures;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Report or change the site features in effect (docs/event-instances.md).
 * Once a state is saved, editing MODULE_* or APP_PROFILE no longer changes
 * it; an operator changes it here or in Admin → Features.
 */
final class SiteFeaturesCommand extends Command
{
    protected $signature = 'ops:site-features
        {--initialize : Save the current effective state unless one is already saved}
        {--set=* : feature=on|off, or preference=value; saved together}';

    protected $description = 'Report, preserve or change site-wide features';

    public function handle(SiteFeatures $features, SiteFeatureChanges $changes): int
    {
        if ($this->option('initialize')) {
            $this->info($features->initialize() ? 'Saved the current features.' : 'Features were already saved; nothing changed.');
        }

        /** @var list<string> $assignments */
        $assignments = $this->option('set');
        if ($assignments !== []) {
            try {
                [$switches, $preferences] = $this->parse($assignments);
                // Audited like a change made in Admin → Features, with no account.
                $saved = $changes->apply($switches, $preferences, $features->revision(), null, SiteFeatureChange::SOURCE_CONSOLE);
            } catch (InvalidArgumentException|SiteFeaturesConflict $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
            $this->info($saved === null ? 'Nothing changed.' : 'Saved.');
        }

        $this->line(json_encode([
            'source' => $features->isSaved() ? 'saved' : 'deployment defaults',
            'revision' => $features->revision(),
            'features' => $features->all(),
            'preferences' => $features->preferences(),
            'home_path' => $features->homePath(),
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $assignments
     * @return array{0: array<string, bool>, 1: array<string, string>}
     */
    private function parse(array $assignments): array
    {
        $switches = [];
        $preferences = [];
        foreach ($assignments as $assignment) {
            [$key, $value] = array_pad(explode('=', $assignment, 2), 2, '');
            if (SiteFeature::tryFrom($key) instanceof SiteFeature) {
                $switches[$key] = match ($value) {
                    'on' => true,
                    'off' => false,
                    default => throw new InvalidArgumentException('Use '.$key.'=on or '.$key.'=off.'),
                };
            } else {
                $preferences[$key] = $value;
            }
        }

        return [$switches, $preferences];
    }
}
