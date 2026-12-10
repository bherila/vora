<?php

namespace App\Console\Commands;

use App\Enums\Audience;
use App\Enums\EventVisibility;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\LocalPhoto;
use App\Services\Media\MediaDuplicateService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaUploadService;
use App\Services\Moderation\RestrictionGate;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Upload a folder of photos to an Event from the host, as one attendee would
 * from the app: the same exact-duplicate refusal, reservation, signed PUTs,
 * completion and version grouping as EventMediaController::upload and the
 * browser client, with the client's derivatives (hash, thumbnail, perceptual
 * hash, EXIF summary, capture time) computed here. Meant for photographers'
 * deliveries: re-running it on the same or a later delivery skips files
 * already in the Event, and a re-edited photo joins its earlier versions.
 * --version-suffix groups a delivery's alternative edits (a black-and-white
 * "copy", say) by name, since such an edit hashes too far from its original.
 */
class ImportEventPhotos extends Command
{
    protected $signature = 'events:import-photos
        {event : The Event\'s ULID or exact name}
        {paths* : Photo files or folders (folders are read recursively, in path order)}
        {--as= : Email of the account the photos are uploaded as}
        {--exclude=* : File-name pattern to skip, such as "*copy.jpg" (repeatable)}
        {--approve : Approve each upload, publishing it to the Event (the account must be an administrator)}
        {--create : Create the Event, visible to everyone, when no Event has this name}
        {--timezone= : Time zone of an Event made with --create, such as America/Denver}
        {--version-suffix= : A file named <name><suffix>.<ext>, such as "0001copy.jpg" for "copy", is added as a version of the photo named <name>.<ext> that this account already has in the Event}
        {--dry-run : Report what would be uploaded or skipped, and change nothing}';

    protected $description = 'Upload local photos to an Event as an attendee, skipping files already in it.';

    /** @var array{uploaded: int, approved: int, duplicate: int, excluded: int, unsupported: int, failed: int} */
    private array $counts = ['uploaded' => 0, 'approved' => 0, 'duplicate' => 0, 'excluded' => 0, 'unsupported' => 0, 'failed' => 0];

    public function handle(EventAccess $access, RestrictionGate $restrictions): int
    {
        if (! $access->enabled()) {
            $this->error('The Event module is not enabled on this instance.');

            return self::FAILURE;
        }
        $user = User::query()->where('email', (string) $this->option('as'))->first();
        if (! $user instanceof User || ! $user->isApproved() || ! $user->canLogin()
            || $restrictions->denies($user, RestrictionCapability::MediaUpload)) {
            $this->error('--as must be the email of an active, approved account that may upload media.');

            return self::FAILURE;
        }
        if ($this->option('approve') && ! $user->isAdmin()) {
            $this->error('--approve needs an administrator account.');

            return self::FAILURE;
        }
        $event = $this->event($user);
        if ($event === null) {
            return self::FAILURE;
        }
        if (! $event->exists) {
            $this->info("Would create Event \"{$event->name}\" ({$event->timezone}).");
        } elseif (! $access->canView($user, $event)) {
            $this->error("{$user->email} cannot see Event \"{$event->name}\".");

            return self::FAILURE;
        }

        $files = $this->files((array) $this->argument('paths'));
        if ($files === null) {
            return self::FAILURE;
        }
        $this->info(sprintf('%d file(s) for "%s"%s.', count($files), $event->name, $this->option('dry-run') ? ' (dry run)' : ''));
        foreach ($files as $path) {
            $this->importFile($path, $user, $event);
        }

        $this->newLine();
        $this->table(array_keys($this->counts), [array_values($this->counts)]);

        return $this->counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function importFile(string $path, User $user, Event $event): void
    {
        $name = basename($path);
        foreach ((array) $this->option('exclude') as $pattern) {
            if (fnmatch((string) $pattern, $name)) {
                $this->counts['excluded']++;

                return;
            }
        }
        $mime = LocalPhoto::mimeType($path);
        $size = (int) filesize($path);
        if ($mime === null || $size < 1 || $size > MediaType::Photo->maxBytes()) {
            $this->line("skip  {$path}: only JPEG and PNG photos within the photo size limit are imported (upload others in the app)");
            $this->counts['unsupported']++;

            return;
        }

        try {
            $fileHash = LocalPhoto::hash($path);
            // Refuse an exact duplicate before an upload URL is signed, as the
            // app's upload endpoint does (docs/media/invariants.md).
            $existing = $event->exists ? app(MediaDuplicateService::class)->findExactDuplicateInEvent($user, $fileHash, $event) : null;
            if ($existing !== null) {
                $this->counts['duplicate']++;
                // A re-run finishes what an earlier run left: a photo uploaded
                // without --approve, or whose approval failed, is approved now.
                if ($this->option('approve') && ! $this->option('dry-run') && $existing->isPendingReview()) {
                    $this->approve($existing, $user);
                    $this->line("dup+ok {$path}: already in the Event as {$existing->ulid}; approved");

                    return;
                }
                $this->line("dup   {$path}: already in the Event as {$existing->ulid}");

                return;
            }
            $versionOf = $this->versionOf($name, $user, $event);
            $note = $versionOf === null ? '' : " (version of {$versionOf->original_filename} {$versionOf->ulid})";
            if ($this->option('dry-run')) {
                $this->line("new   {$path}{$note}");
                $this->counts['uploaded']++;

                return;
            }
            if (! $event->exists) {
                $event->created_by = $user->id;
                $event->save();
                $this->info("Created Event \"{$event->name}\" ({$event->ulid}).");
            }

            $photo = LocalPhoto::read($path, $mime, $fileHash);
            $uploads = app(MediaUploadService::class);
            $reserved = $uploads->createPendingUpload(
                $user, MediaType::Photo, $name, $mime, null, Audience::Everyone, [],
                wantsThumbnail: true, perceptualHash: $photo->perceptualHash, purpose: MediaPurpose::Event, discoverable: false,
                fileHash: $photo->fileHash, expectedSizeBytes: $photo->size, thumbnailSizeBytes: strlen($photo->thumbnail),
                eventId: $event->id, photoMetadata: $photo->metadata, capturedAt: $photo->capturedAt,
            );
            /** @var Media $media */
            $media = $reserved['media'];
            $this->put((string) $reserved['upload_url'], (array) $reserved['upload_headers'], fn () => fopen($path, 'rb'));
            if (is_string($reserved['thumbnail_upload_url'] ?? null)) {
                $this->put($reserved['thumbnail_upload_url'], (array) $reserved['thumbnail_upload_headers'], fn (): string => $photo->thumbnail);
            }
            if (! $uploads->completeUpload($media)) {
                throw new \RuntimeException('storage did not confirm the upload');
            }
            $media->refresh();
            if ($versionOf !== null) {
                // Completion grouped it by perceptual hash, if at all; the name
                // decides. Set before approval, so it is never published alone.
                $media->photo_group_ulid = $versionOf->photo_group_ulid ?? $versionOf->ulid;
                $media->saveQuietly();
            }
            $this->counts['uploaded']++;
            $status = 'up';
            if ($this->option('approve') && $media->isPendingReview()) {
                $this->approve($media, $user);
                $status = 'up+ok';
            }
            $this->line(sprintf('%-5s %s -> %s%s', $status, $path, $media->ulid, $media->photo_group_ulid === null ? '' : " (version of {$media->photo_group_ulid})"));
        } catch (Throwable $exception) {
            report($exception);
            $this->error("fail  {$path}: {$exception->getMessage()}");
            $this->counts['failed']++;
        }
    }

    /**
     * The photo a --version-suffix file is a version of: the one this account
     * uploaded to the Event under the name without the suffix. Null when the
     * name has no suffix; an error when no such photo, or more than one group
     * of them, is there, so the file is never published as a photo of its own.
     */
    private function versionOf(string $name, User $user, Event $event): ?Media
    {
        $suffix = (string) $this->option('version-suffix');
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
        if ($suffix === '' || ! str_ends_with($stem, $suffix) || $stem === $suffix) {
            return null;
        }
        $original = substr($stem, 0, -strlen($suffix)).($extension === '' ? '' : '.'.$extension);
        $matches = $event->exists ? Media::query()->where('event_id', $event->id)->where('user_id', $user->id)
            ->where('purpose', MediaPurpose::Event)->where('type', MediaType::Photo)
            ->where('original_filename', $original)->where('upload_status', 'ready')
            ->where('moderation_status', '!=', ModerationStatus::Rejected)
            ->orderBy('id')->get() : collect();
        if ($matches->isEmpty()) {
            throw new \RuntimeException("no photo named {$original} is in the Event to add this version to; import it first");
        }
        if ($matches->map(fn (Media $photo): string => $photo->photo_group_ulid ?? $photo->ulid)->unique()->count() > 1) {
            throw new \RuntimeException("more than one photo named {$original} is in the Event; add this version in the app");
        }

        return $matches->first();
    }

    /**
     * Approve through the reviewed-copy path under the row lock, as the review
     * queue does. Several imports for one account can run at once, so a
     * deadlock is retried rather than leaving the photo awaiting review.
     */
    private function approve(Media $media, User $user): void
    {
        $approved = DB::transaction(function () use ($media, $user): bool {
            $locked = Media::query()->whereKey($media->id)->lockForUpdate()->firstOrFail();

            return ! $locked->isPendingReview()
                || app(MediaModerationService::class)->approve($locked, $user, 'Approved on import by events:import-photos.');
        }, attempts: 3);
        if (! $approved) {
            throw new \RuntimeException("{$media->ulid} is uploaded but could not be approved; re-run with --approve or review it in the app");
        }
        $this->counts['approved']++;
    }

    /**
     * PUT to a signed URL, retrying transient failures with a fresh body.
     *
     * @param  array<string, string>  $headers
     * @param  callable(): (resource|string|false)  $body
     */
    private function put(string $url, array $headers, callable $body): void
    {
        for ($attempt = 1; ; $attempt++) {
            $contents = $body();
            if ($contents === false) {
                throw new \RuntimeException('the file could not be opened');
            }
            try {
                Http::withHeaders($headers)->timeout(600)
                    ->withBody(Utils::streamFor($contents), $headers['Content-Type'] ?? 'application/octet-stream')
                    ->put($url)->throw();

                return;
            } catch (Throwable $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
                Sleep::sleep(2 * $attempt);
            }
        }
    }

    private function event(User $user): ?Event
    {
        $key = (string) $this->argument('event');
        $matches = Event::query()->where('ulid', $key)->orWhere('name', $key)->get();
        if ($matches->count() === 1) {
            if ($this->option('create')) {
                $this->info("Event \"{$matches->first()->name}\" already exists; using it.");
            }

            return $matches->first();
        }
        if ($matches->count() > 1) {
            $this->error("More than one Event is named \"{$key}\"; pass its ULID.");

            return null;
        }
        if (! $this->option('create')) {
            $this->error("No Event is named \"{$key}\". Pass --create (and --timezone) to create it.");

            return null;
        }
        $timezone = (string) $this->option('timezone');
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            $this->error('--create needs --timezone, an IANA time zone such as America/Denver.');

            return null;
        }

        return new Event(['name' => $key, 'visibility' => EventVisibility::Everyone, 'timezone' => $timezone]);
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>|null
     */
    private function files(array $paths): ?array
    {
        $files = [];
        foreach ($paths as $path) {
            if (is_file($path)) {
                $files[] = $path;
            } elseif (is_dir($path)) {
                foreach (Finder::create()->files()->in($path)->ignoreDotFiles(true)->sortByName(true) as $file) {
                    $files[] = $file->getPathname();
                }
            } else {
                $this->error("{$path} is not a file or folder.");

                return null;
            }
        }

        return $files;
    }
}
