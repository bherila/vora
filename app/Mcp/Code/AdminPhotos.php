<?php

namespace App\Mcp\Code;

use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventMediaQueries;
use App\Services\Events\EventPhotoVersions;
use App\Services\Media\PhotoVersionGroups;
use App\Support\PerceptualHash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

final class AdminPhotos
{
    public const CATALOG = [
        'preview_event_photos' => '{action: approve|add|remove|consolidate|group, label?: existing tag slug required for add/remove, files?: ULID[1..200], ...admin_event_photos filters}. Propose matching changes only. Up to 24 pending stills, 2000 approved tags or 60 maintenance items per page. Return review_url to admin. No edits here. Continue via next_after.',
        'photo_storage' => '{mode: summary|active|retired|verify_pair, file?: ULID, after?: number}. Summary of visible Event stills and site photo-disk retirements. Check active reviewed objects or retired uploads in pages of 10, pass next_after as after. verify_pair streams both copies of one eligible file without changing it.',
        'admin_event_photos' => '{prefix?: literal filename prefix, event_ulid?: ULID, attendee_id?: number, status?: pending|approved, tag?: slug, after?: ULID}. Across uploaders, 50 ready submitted photos per page. Returns photos (file, filename, event, attendee_id, status, tags, bytes, consolidated, batch_eligible), next_after.',
        'compare_event_photos' => '{prefix: string, other_prefix?: string, event_ulid?: ULID}. Compare at most 1000 approved photos per disjoint prefix, or within one prefix. Reports exact and visual pairs, unknowns and examples. Never deletes.',
    ];

    public function __construct(private EventMediaQueries $queries) {}

    public function run(User $actor, string $name, array $args): array
    {
        return match ($name) {
            'preview_event_photos' => app(PhotoReview::class)->propose($actor, $args),
            'photo_storage' => app(PhotoStorage::class)->report($this, $actor, $args),
            'admin_event_photos' => $this->listing($actor, $args),
            'compare_event_photos' => $this->compare($actor, $args),
        };
    }

    public function validate(array $args, array $extra = []): array
    {
        $rules = [
            'prefix' => ['sometimes', 'string', 'min:1', 'max:150'],
            'event_ulid' => ['sometimes', 'string', 'ulid'],
            'attendee_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'string', 'in:approved,pending'],
            'tag' => ['sometimes', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/D'],
            ...$extra,
        ];
        abort_if(array_diff_key($args, $rules), 422);

        return Validator::make($args, $rules)->validate();
    }

    /** @return Builder<Media> */
    public function query(User $actor, array $filters = []): Builder
    {
        $query = $this->queries->visibleTo($actor)->setEagerLoads([])
            ->where('media.type', 'photo')->where('media.upload_status', 'ready')
            ->whereNotNull('media.submitted_at')->whereHas('event')
            ->whereIn('media.moderation_status', ['approved', 'pending']);
        if (isset($filters['prefix'])) {
            $lower = $query->getConnection()->getDriverName() === 'sqlite' ? 'vora_unicode_lower' : 'LOWER';
            $query->whereRaw("INSTR({$lower}(media.original_filename), ?) = 1", [mb_strtolower($filters['prefix'])]);
        }
        if (isset($filters['event_ulid'])) {
            $query->whereHas('event', fn ($q) => $q->where('ulid', $filters['event_ulid']));
        }
        if (isset($filters['tag'])) {
            $query->whereHas('tags', fn ($q) => $q->where('slug', $filters['tag']));
        }
        if (isset($filters['attendee_id'])) {
            $query->where('media.user_id', $filters['attendee_id']);
        }
        if (isset($filters['status'])) {
            $query->where('media.moderation_status', $filters['status']);
        }

        return $query;
    }

    private function listing(User $actor, array $args): array
    {
        $filters = $this->validate($args, ['after' => ['sometimes', 'string', 'ulid']]);
        $rows = $this->query($actor, $filters)->with(['event:id,ulid', 'tags'])
            ->when(isset($filters['after']), fn ($q) => $q->where('media.ulid', '>', $filters['after']))
            ->orderBy('media.ulid')->limit(51)->get();
        $page = $rows->take(50);

        return ['photos' => $page->map(fn (Media $m) => [
            'file' => $m->ulid, 'filename' => $m->original_filename, 'event' => $m->event->ulid,
            'attendee_id' => $m->user_id, 'status' => $m->moderation_status->value,
            'tags' => $m->tags->pluck('slug')->all(), 'bytes' => $m->size_bytes,
            'consolidated' => $m->original_object_id !== null && $m->original_object_id === $m->reviewed_object_id,
            'batch_eligible' => $m->canBatchApproveEventPhoto(),
        ])->all(), 'next_after' => $rows->count() > 50 ? $page->last()->ulid : null];
    }

    private function compare(User $actor, array $args): array
    {
        $filters = $this->validate($args, ['prefix' => ['required', 'string', 'max:150'], 'other_prefix' => ['sometimes', 'string', 'min:1', 'max:150']]);
        abort_if(isset($filters['status']) && $filters['status'] !== 'approved', 422);
        abort_unless(RateLimiter::attempt('photo-compare:'.$actor->id, 5, fn () => true), 429);
        $load = function (string $prefix) use ($actor, $filters) {
            $rows = $this->query($actor, [...$filters, 'status' => 'approved', 'prefix' => $prefix])
                ->limit(1001)->get(['id', 'ulid', 'version_sha256', 'version_hash', 'version_group_ulid']);
            abort_if($rows->count() > 1000, 422);

            return $rows;
        };
        $a = $load($filters['prefix']);
        $within = ! isset($filters['other_prefix']);
        $b = $within ? $a : $load($filters['other_prefix']);
        abort_if(! $within && array_intersect($a->modelKeys(), $b->modelKeys()), 422);
        $all = $a->merge($b);
        $hashes = $all->mapWithKeys(fn ($m) => [$m->id => EventPhotoVersions::normalizeHash($m->version_hash)]);
        $exact = $visual = $grouped = 0;
        $samples = [];
        // Avoid millions of model attribute lookups on a full comparison.
        $left = $a->map(fn ($m) => (object) $m->getAttributes())->all();
        $right = $within ? $left : $b->map(fn ($m) => (object) $m->getAttributes())->all();
        foreach ($left as $one) {
            foreach ($right as $two) {
                if ($within && $two->id <= $one->id) {
                    continue;
                }
                $same = $one->version_sha256 !== null && $one->version_sha256 === $two->version_sha256;
                $distance = PerceptualHash::hammingDistance($hashes[$one->id], $hashes[$two->id]);
                $near = $distance !== null && $distance <= PhotoVersionGroups::MAX_DISTANCE;
                $exact += (int) $same;
                $visual += (int) $near;
                $grouped += (int) ($one->version_group_ulid !== null && $one->version_group_ulid === $two->version_group_ulid);
                if (($same || $near) && count($samples) < 25) {
                    $samples[] = [$one->ulid, $two->ulid, $same, $distance];
                }
            }
        }

        return ['left' => $a->count(), 'right' => $b->count(), 'exact_pairs' => $exact, 'visual_pairs' => $visual,
            'grouped_pairs' => $grouped, 'missing_sha256' => $all->whereNull('version_sha256')->count(),
            'missing_visual' => $hashes->filter(fn ($h) => $h === null)->count(), 'examples' => $samples];
    }
}
