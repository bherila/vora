<?php

namespace App\Services\Media;

use App\Console\Commands\ResolveDerivedMedia;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\FileStorageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Where every uploaded video is on its way to being watchable, for Admin →
 * Media processing (docs/media/media-processing.md). There is no queue to ask:
 * the state of a video follows from its row and from what the transcoder left
 * in its output bucket (VideoWorkerRecords, read from the cache here).
 *
 * The clip of a Live Photo is encoded like a video, so it is listed as one.
 *
 * @phpstan-import-type Records from VideoWorkerRecords
 * @phpstan-import-type Failure from VideoWorkerRecords
 * @phpstan-import-type Worker from VideoWorkerRecords
 *
 * @phpstan-type Entry array{media: Media, state: string, since: ?string, failure: ?Failure}
 */
class VideoQueue
{
    /** Unfinished videos looked at, longest waiting first. */
    public const MAX_UNFINISHED = 500;

    /** Rows sent for each section of the page; its count is always complete. */
    public const MAX_ROWS = 100;

    /** Finished videos behind the usual wait. */
    private const MAX_TIMED = 200;

    /** The transcoder's own default (TOMBSTONE_MAX_ATTEMPTS), until it says. */
    private const DEFAULT_MAX_ATTEMPTS = 3;

    /** Silence a worker is allowed on top of the wait it announced. */
    private const GRACE_SECONDS = 300;

    public const STATE_FAILED = 'failed';

    public const STATE_STUCK = 'stuck';

    /** Old, and still without the copy the transcoder reads. */
    public const STATE_COPY_STUCK = 'copy_stuck';

    public const STATE_ENCODING = 'encoding';

    public const STATE_CLOUD = 'cloud';

    public function __construct(
        private readonly VideoWorkerRecords $records,
        private readonly FileStorageService $storage,
    ) {}

    /**
     * How many things need an administrator: videos that will not finish by
     * themselves, and a transcoder that has stopped. One query and the cache.
     */
    public function needsYou(): int
    {
        if (! $this->records->configured()) {
            return 0;
        }
        $records = $this->records->read();
        $entries = $this->entries($this->unfinished()->limit(self::MAX_UNFINISHED)->get(), $records);

        return $this->needing($entries)->count() + ($this->worker($records['transcoder'])['state'] === 'stopped' ? 1 : 0);
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $records = $this->records->read();
        $rows = $this->unfinished()->with(['user:id,name', 'event:id,name'])->limit(self::MAX_UNFINISHED)->get();
        $entries = $this->entries($rows, $records);
        $needs = $this->needing($entries);
        $encoding = $entries->whereIn('state', [self::STATE_ENCODING, self::STATE_CLOUD])->values();
        $waiting = $entries->diffKeys($needs)->whereNotIn('state', [self::STATE_ENCODING, self::STATE_CLOUD])->values();
        $beyond = $rows->count() < self::MAX_UNFINISHED ? 0 : max(0, $this->unfinished()->count() - $rows->count());

        $ready = $this->ready()->with(['user:id,name', 'event:id,name'])->limit(self::MAX_ROWS)->get();
        $worker = $this->worker($records['transcoder']);

        return [
            'configured' => $this->records->configured(),
            'read_at' => $records['read_at'],
            'read_failed' => $records['failed'],
            'worker' => $worker,
            'max_attempts' => $this->maxAttempts($records),
            'usual_wait_seconds' => $this->usualWaitSeconds(),
            'needs_you' => $needs->count() + ($worker['state'] === 'stopped' ? 1 : 0),
            'attention' => $this->section($needs, $needs->count()),
            'encoding' => $this->section($encoding, $encoding->count()),
            'waiting' => $this->section($waiting, $waiting->count() + $beyond),
            'ready' => [
                'total' => $this->ready()->count(),
                'items' => $ready->map(fn (Media $media): array => [
                    ...$this->item($media),
                    'uploaded_at' => $media->created_at?->toIso8601String(),
                    'ready_at' => $this->readyAt($media)?->toIso8601String(),
                ])->all(),
            ],
        ];
    }

    /**
     * The files the transcoder should be encoding or has yet to encode.
     *
     * @return list<string>
     */
    public function unfinishedSourceKeys(): array
    {
        return $this->unfinished()->limit(self::MAX_UNFINISHED)->get()
            ->map(fn (Media $media): string => $this->sourceKey($media))->values()->all();
    }

    /** The file the transcoder reads: the video, or a Live Photo's clip. */
    public function sourceKey(Media $media): string
    {
        return $media->type->isVideo() ? $media->playbackObjectKey() : (string) ($media->live_reviewed_object_key ?? $media->live_object_key);
    }

    /** Whether the media has a video, or a clip, that is not encoded yet. */
    public function isUnfinished(Media $media): bool
    {
        return $this->unfinished()->whereKey($media->id)->exists();
    }

    /**
     * Whether a worker runs, as far as its status file tells. `unknown` when
     * there is none: a transcoder from before it wrote one.
     *
     * @param  Worker|null  $worker
     * @return array{state: 'working'|'stopped'|'unknown', seen_at: ?string}
     */
    public function worker(?array $worker): array
    {
        if ($worker === null) {
            return ['state' => 'unknown', 'seen_at' => null];
        }
        $seenAt = Carbon::parse($worker['updated_at']);
        // During a pass it reports at least once a minute.
        $allowed = $worker['state'] === 'running' ? self::GRACE_SECONDS : ($worker['sweep_seconds'] !== null
            ? $worker['sweep_seconds'] + self::GRACE_SECONDS
            : max(1, (int) config('media.transcoder_silent_after_minutes', 60)) * 60);

        return [
            'state' => $seenAt->copy()->addSeconds($allowed)->isPast() ? 'stopped' : 'working',
            'seen_at' => $worker['updated_at'],
        ];
    }

    /** @return Builder<Media> */
    public function unfinished(): Builder
    {
        return Media::query()
            ->where('upload_status', 'ready')
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->where(fn (Builder $rows) => $rows
                ->where(fn (Builder $video) => $video->where('type', MediaType::Video->value)->whereNull('hls_content_id'))
                ->orWhere(fn (Builder $clip) => $clip->where('type', MediaType::Photo->value)->whereNotNull('live_object_key')->whereNull('live_hls_content_id')))
            ->orderBy('created_at')->orderBy('id');
    }

    /**
     * Encoded in the last day. The time of the last lookup is the time the
     * result was found: nothing is looked up after that.
     *
     * @return Builder<Media>
     */
    private function ready(): Builder
    {
        $since = now()->subDay();

        return Media::query()
            ->where('upload_status', 'ready')
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->where(fn (Builder $rows) => $rows
                ->where(fn (Builder $video) => $video->where('type', MediaType::Video->value)->whereNotNull('hls_content_id')->where('hls_checked_at', '>=', $since))
                ->orWhere(fn (Builder $clip) => $clip->where('type', MediaType::Photo->value)->whereNotNull('live_hls_content_id')->where('live_hls_checked_at', '>=', $since)))
            ->orderByRaw('CASE WHEN type = ? THEN hls_checked_at ELSE live_hls_checked_at END DESC', [MediaType::Video->value])
            ->orderByDesc('id');
    }

    private function readyAt(Media $media): ?Carbon
    {
        return $media->type->isVideo() ? $media->hls_checked_at : $media->live_hls_checked_at;
    }

    /** The median time from upload to ready over the last day, or null with nothing to go by. */
    private function usualWaitSeconds(): ?int
    {
        $waits = $this->ready()->limit(self::MAX_TIMED)->get(['id', 'type', 'created_at', 'hls_checked_at', 'live_hls_checked_at'])
            ->map(fn (Media $media): ?int => $media->created_at === null ? null : (int) max(0, $media->created_at->diffInSeconds($this->readyAt($media))))
            ->filter(fn (?int $seconds): bool => $seconds !== null);

        return $waits->isEmpty() ? null : (int) $waits->median();
    }

    /**
     * @param  Collection<int, Media>  $rows
     * @param  Records  $records
     * @return Collection<int, Entry>
     */
    private function entries(Collection $rows, array $records): Collection
    {
        return $rows->values()->toBase()->map(fn (Media $media): array => $this->entry($media, $records));
    }

    /**
     * @param  Records  $records
     * @return Entry
     */
    private function entry(Media $media, array $records): array
    {
        $key = $this->sourceKey($media);
        $worker = $records['transcoder'];
        $failure = $records['failures'][$key] ?? null;
        $entry = static fn (string $state, ?string $since = null): array => ['media' => $media, 'state' => $state, 'since' => $since, 'failure' => $failure];

        if ($worker !== null && $worker['state'] === 'running' && $worker['current_key'] === $key && $this->worker($worker)['state'] === 'working') {
            return $entry(self::STATE_ENCODING, $worker['current_since']);
        }
        $cloud = $records['cloud'][$key] ?? null;
        if ($cloud !== null) {
            return $entry($cloud['state'] === 'encoding' ? self::STATE_CLOUD : 'cloud_'.$cloud['state'], $cloud['since']);
        }
        if ($failure !== null && $failure['attempts'] >= $this->maxAttempts($records)
            // A newer transcoder tries a video that an older one gave up.
            && ($worker === null || $worker['version'] === '' || $worker['version'] === $failure['version'])) {
            return $entry(self::STATE_FAILED);
        }
        $old = $media->created_at?->lte(now()->subHours(ResolveDerivedMedia::STUCK_AFTER_HOURS)) === true;
        $copying = $media->isPendingReview() && ($media->type->isVideo() ? $media->reviewed_object_key : $media->live_reviewed_object_key) === null;
        // The same rule as the alert media:resolve-derived sends. Only videos
        // with a copy are counted there, so others go by their age alone.
        $lookedFor = $copying || ! $media->type->isVideo() || (int) $media->derived_lookup_attempts >= ResolveDerivedMedia::STUCK_AFTER_ATTEMPTS;
        if ($old && $lookedFor) {
            return $entry($copying ? self::STATE_COPY_STUCK : self::STATE_STUCK);
        }

        return $entry($copying ? 'copying' : ($failure !== null ? 'retrying' : 'waiting'));
    }

    /**
     * @param  Collection<int, Entry>  $entries
     * @return Collection<int, Entry> with the keys they had
     */
    private function needing(Collection $entries): Collection
    {
        return $entries->whereIn('state', [self::STATE_FAILED, self::STATE_STUCK, self::STATE_COPY_STUCK]);
    }

    /** @param  Records  $records */
    private function maxAttempts(array $records): int
    {
        return $records['transcoder']['max_attempts'] ?? self::DEFAULT_MAX_ATTEMPTS;
    }

    /**
     * @param  Collection<int, Entry>  $entries
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    private function section(Collection $entries, int $total): array
    {
        return ['total' => $total, 'items' => $entries->take(self::MAX_ROWS)->values()->map(fn (array $entry): array => [
            ...$this->item($entry['media']),
            'state' => $entry['state'],
            'since' => $entry['since'],
            'uploaded_at' => $entry['media']->created_at?->toIso8601String(),
            'failure' => $entry['failure'] === null ? null : [
                'reason' => self::reason($entry['failure']['error']),
                'error' => $entry['failure']['error'],
                'attempts' => $entry['failure']['attempts'],
                'failed_at' => $entry['failure']['failed_at'],
                'version' => $entry['failure']['version'],
            ],
        ])->all()];
    }

    /**
     * What a row shows of the media. Nothing that identifies the content of a
     * private chat: administrators see that only when someone reports it.
     *
     * @return array<string, mixed>
     */
    private function item(Media $media): array
    {
        $video = $media->type->isVideo();
        $private = $media->purpose === MediaPurpose::Chat;
        $thumbnail = $private ? null : $media->playbackThumbnailKey();

        return [
            'id' => $media->id,
            'clip' => ! $video,
            'private' => $private,
            'name' => $private ? null : ($media->title ?: $media->original_filename),
            'url' => $private ? null : '/m/'.$media->ulid,
            'uploader' => $media->user?->name,
            'event' => $private ? null : $media->event?->name,
            'thumbnail_url' => $thumbnail === null ? null : $this->storage->getSignedViewUrl(
                (string) config('media.thumbnail_disk'), $thumbnail, (int) config('media.view_url_ttl', 60), 'image/jpeg', stable: true,
            ),
            'extension' => strtolower(pathinfo($this->sourceKey($media), PATHINFO_EXTENSION)),
            'size_bytes' => $video ? $media->size_bytes : $media->live_size_bytes,
            'duration_ms' => $video ? $media->video_duration_ms : $media->live_duration_ms,
            'width' => $video ? $media->video_width : null,
            'height' => $video ? $media->video_height : null,
            'fps' => $video ? $media->video_fps : null,
        ];
    }

    /**
     * What a failure most likely means, from ffmpeg's words. A hint for the
     * page: the message itself is always shown with it.
     */
    private static function reason(string $error): string
    {
        return match (true) {
            preg_match('/moov atom not found|end of file|partial file/i', $error) === 1 => 'incomplete',
            str_contains($error, 'no video stream') => 'no_video',
            str_contains($error, 'MAX_SOURCE_DURATION_SECONDS') => 'too_long',
            str_contains($error, 'ENCODE_TIMEOUT_SECONDS') => 'too_slow',
            preg_match('/unsupported video|invalid data found/i', $error) === 1 => 'unreadable',
            default => 'unknown',
        };
    }
}
