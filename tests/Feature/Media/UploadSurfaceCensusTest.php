<?php

namespace Tests\Feature\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\UploadDestinationKind;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaDuplicateService;
use App\Services\Uploads\Destinations\UploadDestinations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Symfony\Component\Finder\Finder;
use Tests\Feature\Uploads\UploadDestinationDuplicateTest;
use Tests\TestCase;

/**
 * Upload surface census: every place that can make the browser send bytes to
 * storage, and the duplicate policy each one follows (docs/media/invariants.md).
 *
 * 1. **Presign call sites.** Every call to FileStorageService's upload
 *    presigners outside FileStorageService itself is listed in PRESIGN_SITES.
 * 2. **Upload surfaces.** Every method that calls
 *    MediaUploadService::createPendingUpload() is a routed controller action
 *    listed in UPLOAD_SURFACES with the exact-duplicate check it runs *before*
 *    the call (so a duplicate is refused before a URL is signed), or with an
 *    exemption and its reason.
 * 3. **Similarity scope.** Every MediaPurpose says which of the owner's media
 *    its near-duplicate flags compare against, or why it is never flagged, and
 *    MediaDuplicateService::similarityScope() agrees.
 * 4. **Destination strategies.** POST /api/uploads hands the duplicate scope
 *    to a strategy per UploadDestinationKind, which reading the controller
 *    cannot follow. Every kind has its strategy, and UploadDestinationDuplicateTest
 *    proves for each one that an in-scope duplicate is refused with 409 before
 *    anything is presigned, and that bytes outside the scope are presigned.
 *
 * A new upload endpoint, presigner call or media purpose fails this census
 * until it is classified here. Entries that no longer match code fail too, so
 * the lists cannot rot.
 */
final class UploadSurfaceCensusTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Calls of the upload presigners outside FileStorageService, keyed
     * "Class@method", with what reserves the upload and enforces its policy.
     *
     * @var array<string, string>
     */
    private const PRESIGN_SITES = [
        'App\Services\Media\MediaUploadService@signPending' => 'New or replayed reservations after the same owner and duplicate checks. The original, its thumbnail and a photo\'s display copy for every '
            .'media upload; each surface that reaches it is classified in UPLOAD_SURFACES.',
        'App\Services\Media\MediaUploadService@signedMultipartPartUrls' => 'Parts of an upload whose media row '
            .'createPendingUpload already reserved, so its duplicate check already ran.',
        'App\Services\Media\MediaUploadService@initMultipartUploadLocked' => 'Starts the multipart session for a '
            .'media row createPendingUpload already reserved; same as above.',
        'App\Services\Media\MediaDerivativeRebuildService@presign' => 'An administrator\'s rebuilt thumbnail or display copy '
            .'(docs/media/thumbnail-rebuild.md): a derivative of an existing, reviewed-or-pending media row that '
            .'replaces its missing or bad one, not new media. No row is reserved and nothing is added to anyone\'s '
            .'media, so exact-duplicate and similarity checks do not apply. Reserved by an admin-only, throttled '
            .'start route; bound to a new key, its exact length and image/jpeg, and verified on completion.',
        'App\Services\Media\VideoMomentService@create' => 'A single still frame the browser captures from a video '
            .'while marking a moment, not a file the user chose; bounded and checked on acceptance. Exempt from '
            .'duplicate checks.',
        'App\Services\Media\Backup\BackupBucket@write' => 'Signs nothing for a browser. The scheduled backup, or an '
            .'operator restoring from it, streams a stored upload to the same key in the other bucket '
            .'(docs/media/backup.md). No row is reserved and no media is added, so there is no duplicate to refuse.',
    ];

    /**
     * Controller actions that call createPendingUpload(), keyed "Class@method".
     * `exact` names the MediaDuplicateService method the action calls before
     * createPendingUpload(); null needs an `exempt` reason.
     *
     * @var array<string, array{exact: ?string, exempt?: string}>
     */
    private const UPLOAD_SURFACES = [
        'App\Http\Controllers\MediaController@store' => ['exact' => 'findExactDuplicate'],
        'App\Http\Controllers\Events\EventMediaController@upload' => ['exact' => 'findExactDuplicateInEvent'],
        'App\Http\Controllers\LibraryController@upload' => ['exact' => 'findExactDuplicateInLibrary'],
        // A private upload (stored as gallery media until Submit) is checked in
        // its intended destination's scope plus the owner's unsubmitted uploads,
        // never the gallery's: Submit checks again in the final destination.
        // The scope is the destination strategy's; this textual check only
        // proves the call precedes the reservation, and
        // UploadDestinationDuplicateTest proves each kind's scope by behaviour.
        'App\Http\Controllers\UploadController@reserve' => ['exact' => 'findExactDuplicateForPrivateUpload'],
        'App\Http\Controllers\ProfileController@storeProfilePicture' => ['exact' => null, 'exempt' => 'One small '
            .'avatar that replaces the previous one, which is deleted once unreferenced; the client sends no hash.'],
        'App\Http\Controllers\CharacterController@storeProfilePicture' => ['exact' => null, 'exempt' => 'A '
            .'character avatar, replacing the previous one like the account avatar; the client sends no hash.'],
    ];

    /**
     * Artisan commands that call createPendingUpload(), keyed "Class@method",
     * with the console command that reaches the method. Only someone with a
     * shell on the host can run them, so they need no route or throttle, but
     * they follow the same exact-duplicate rule as UPLOAD_SURFACES.
     *
     * @var array<string, array{exact: string, command: string}>
     */
    private const OPERATOR_SURFACES = [
        'App\Console\Commands\ImportEventPhotos@importFile' => ['exact' => 'findExactDuplicateInEvent', 'command' => 'events:import-photos'],
    ];

    /**
     * Methods that move an existing media row to another purpose (assign
     * `purpose` outside MediaUploadService), keyed "Class@method", with the
     * exact check that refuses a byte-identical file already in the new
     * destination before the row moves, and the method that runs it. Today
     * only Submit's transition of a private upload into an event, by the event
     * destination strategy.
     *
     * @var array<string, array{exact: string, checked_by: string, reason: string}>
     */
    private const PURPOSE_TRANSITIONS = [
        'App\Services\Uploads\Destinations\EventDestination@adopt' => [
            'exact' => 'exactDuplicateHashes',
            'checked_by' => 'App\Services\Uploads\UploadSubmitService@adoptionRefusals',
            'reason' => 'Submit plans every file (plan() calls adoptionRefusals(), which runs the destination strategy\'s '
                .'bulk exact check excluding the drafts, then checks for repeats within the request) before it applies any; a duplicate refuses the whole Submit. '
                .'UploadSubmitTest covers the event refusal by behaviour.',
        ],
    ];

    /**
     * What each purpose's near-duplicate flags compare against: a description,
     * or null when the purpose is never flagged (reason in the comment).
     *
     * @var array<string, ?string>
     */
    private const SIMILARITY_BY_PURPOSE = [
        // Direct photos share verified bytes only, never similarity flags.
        'chat' => null,
        'gallery' => "The owner's gallery media.",
        'library' => "The owner's own uploads that are in their Library.",
        // Grouped as versions of one another by EventPhotoVersions instead.
        'event' => null,
        // A replacement avatar is meant to resemble the one it replaces.
        'profile_picture' => null,
    ];

    private const PRESIGNERS = ['getSignedUploadUrl', 'getSignedMultipartUploadPartUrl', 'createMultipartUpload'];

    public function test_every_presign_call_site_is_classified(): void
    {
        $found = $this->callSites(self::PRESIGNERS, exclude: 'App\Services\FileStorageService');

        $this->assertSame([], array_values(array_diff($found, array_keys(self::PRESIGN_SITES))),
            'These methods presign browser uploads but are not in UploadSurfaceCensusTest::PRESIGN_SITES. Add each '
            .'with how its upload is reserved and which duplicate policy covers it (docs/media/invariants.md).');
        $this->assertSame([], array_values(array_diff(array_keys(self::PRESIGN_SITES), $found)),
            'These PRESIGN_SITES entries no longer presign an upload; remove them.');
    }

    public function test_every_upload_surface_checks_for_an_exact_duplicate_before_presigning_or_is_exempt(): void
    {
        $found = $this->callSites(['createPendingUpload'], exclude: 'App\Services\Media\MediaUploadService');
        $surfaces = [...array_keys(self::UPLOAD_SURFACES), ...array_keys(self::OPERATOR_SURFACES)];

        $this->assertSame([], array_values(array_diff($found, $surfaces)),
            'These methods reserve uploads (createPendingUpload) but are not in UploadSurfaceCensusTest::'
            .'UPLOAD_SURFACES or OPERATOR_SURFACES. Call a MediaDuplicateService exact check scoped to the '
            .'destination before createPendingUpload() and list it, or list it as exempt with a reason.');
        $this->assertSame([], array_values(array_diff($surfaces, $found)),
            'These UPLOAD_SURFACES or OPERATOR_SURFACES entries no longer reserve uploads; remove them.');

        $routed = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => ltrim((string) $route->getActionName(), '\\'))->all();
        foreach (self::UPLOAD_SURFACES as $site => $policy) {
            $this->assertContains($site, $routed, "{$site} reserves uploads but is not a route action; uploads must be reserved by a routed, throttled endpoint.");

            if ($policy['exact'] === null) {
                $this->assertNotEmpty($policy['exempt'] ?? '', "{$site} has no exact check and no exemption reason.");

                continue;
            }
            $this->assertExactCheckPrecedesReservation($site, $policy['exact']);
        }

        $commands = Artisan::all();
        foreach (self::OPERATOR_SURFACES as $site => $policy) {
            [$class] = explode('@', $site);
            $this->assertNotContains($site, $routed, "{$site} is routed; list it in UPLOAD_SURFACES instead.");
            $this->assertArrayHasKey($policy['command'], $commands, "{$site}: no console command named {$policy['command']}.");
            $this->assertInstanceOf($class, $commands[$policy['command']], "{$site} is not the class of console command {$policy['command']}.");
            $this->assertExactCheckPrecedesReservation($site, $policy['exact']);
        }
    }

    private function assertExactCheckPrecedesReservation(string $site, string $exact): void
    {
        [$class, $method] = explode('@', $site);
        $body = $this->methodSource($class, $method);
        $this->assertTrue(method_exists(MediaDuplicateService::class, $exact), "{$site}: MediaDuplicateService::{$exact}() does not exist.");
        $check = strpos($body, '->'.$exact.'(');
        $this->assertNotFalse($check, "{$site} must call MediaDuplicateService::{$exact}() before createPendingUpload().");
        $this->assertLessThan(strpos($body, 'createPendingUpload('), $check,
            "{$site} calls {$exact}() after createPendingUpload(): the duplicate must be refused before a URL is signed.");
    }

    public function test_every_purpose_transition_checks_its_new_destination_for_an_exact_duplicate(): void
    {
        $found = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $source = $file->getContents();
            if (preg_match_all('/->purpose\s*=(?!=)|[\'"]purpose[\'"]\s*=>\s*MediaPurpose::(?!class\b)/', $source, $assignments, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            preg_match('/^namespace\s+([^;]+);/m', $source, $namespace);
            preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $source, $class);
            $fqcn = ($namespace[1] ?? '').'\\'.($class[1] ?? '');
            if ($fqcn === 'App\Services\Media\MediaUploadService') {
                continue;
            }
            foreach ($assignments[0] as [, $offset]) {
                preg_match_all('/function\s+(\w+)\s*\(/', substr($source, 0, $offset), $functions);
                $found[] = $fqcn.'@'.end($functions[1]);
            }
        }
        $found = array_values(array_unique($found));

        $this->assertSame([], array_values(array_diff($found, array_keys(self::PURPOSE_TRANSITIONS))),
            'These methods change an existing media row\'s purpose but are not in UploadSurfaceCensusTest::'
            .'PURPOSE_TRANSITIONS. Refuse a byte-identical file already in the new destination first and list it.');
        $this->assertSame([], array_values(array_diff(array_keys(self::PURPOSE_TRANSITIONS), $found)),
            'These PURPOSE_TRANSITIONS entries no longer change a purpose; remove them.');
        foreach (self::PURPOSE_TRANSITIONS as $site => $policy) {
            [$class, $method] = explode('@', $policy['checked_by']);
            $this->assertTrue(method_exists(MediaDuplicateService::class, $policy['exact']), "{$site}: MediaDuplicateService::{$policy['exact']}() does not exist.");
            $this->assertStringContainsString('->'.$policy['exact'].'(', $this->methodSource($class, $method),
                "{$site}: {$policy['checked_by']} must call MediaDuplicateService::{$policy['exact']}().");
            $this->assertNotEmpty($policy['reason']);
        }
    }

    public function test_every_upload_destination_kind_has_a_strategy_and_a_behavioural_duplicate_test(): void
    {
        foreach (UploadDestinationKind::cases() as $kind) {
            $this->assertSame($kind, UploadDestinations::for($kind)->kind(), "The strategy for '{$kind->value}' is for another kind.");
        }

        $kinds = UploadDestinationKind::values();
        sort($kinds);
        $tested = array_keys(UploadDestinationDuplicateTest::destinations());
        sort($tested);
        $this->assertSame($kinds, $tested,
            'Every UploadDestinationKind must be in UploadDestinationDuplicateTest::destinations(), with media in and out '
            .'of its duplicate scope: strategy dispatch hides the scope from this textual census.');
    }

    public function test_every_media_purpose_declares_its_similarity_scope(): void
    {
        $purposes = MediaPurpose::values();
        sort($purposes);
        $declared = array_keys(self::SIMILARITY_BY_PURPOSE);
        sort($declared);
        $this->assertSame($purposes, $declared,
            'Every MediaPurpose must be in UploadSurfaceCensusTest::SIMILARITY_BY_PURPOSE, with what its near-duplicate '
            .'flags compare against (and MediaDuplicateService::similarityScope() handling it), or null with a reason.');

        $owner = User::factory()->create();
        foreach (self::SIMILARITY_BY_PURPOSE as $purpose => $scope) {
            $media = Media::factory()->for($owner)->make(['id' => 1, 'type' => MediaType::Photo, 'purpose' => MediaPurpose::from($purpose)]);
            $this->assertSame($scope === null, app(MediaDuplicateService::class)->similarityScope($media) === null,
                "MediaDuplicateService::similarityScope() disagrees with the census for purpose '{$purpose}'.");
        }
    }

    /**
     * "Class@method" of every method under app/ that calls one of $names
     * as a method (`->name(`), excluding the class that defines them.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function callSites(array $names, string $exclude): array
    {
        $pattern = '/->('.implode('|', array_map('preg_quote', $names)).')\s*\(/';
        $sites = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $source = $file->getContents();
            if (preg_match($pattern, $source) !== 1) {
                continue;
            }
            preg_match('/^namespace\s+([^;]+);/m', $source, $namespace);
            preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $source, $class);
            $fqcn = ($namespace[1] ?? '').'\\'.($class[1] ?? '');
            if ($fqcn === $exclude) {
                continue;
            }
            preg_match_all($pattern, $source, $calls, PREG_OFFSET_CAPTURE);
            foreach ($calls[0] as [, $offset]) {
                preg_match_all('/function\s+(\w+)\s*\(/', substr($source, 0, $offset), $functions);
                $sites[] = $fqcn.'@'.end($functions[1]);
            }
        }
        $sites = array_values(array_unique($sites));
        sort($sites);

        return $sites;
    }

    private function methodSource(string $class, string $method): string
    {
        $reflection = new ReflectionMethod($class, $method);
        $lines = file((string) $reflection->getFileName());

        return implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    }
}
