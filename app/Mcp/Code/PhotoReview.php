<?php

namespace App\Mcp\Code;

use App\Mcp\UploadConnection;
use App\Models\Media;
use App\Models\MediaTag;
use App\Models\User;
use App\Services\Media\MediaModerationService;
use App\Services\Media\PhotoConsolidation;
use App\Services\Media\PhotoVersionGroups;
use App\Services\Media\ReviewedPhotoFingerprint;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class PhotoReview
{
    public function __construct(private UploadConnection $connection, private AdminPhotos $photos, private PhotoConsolidation $cleanup) {}

    private function key(User $user, string $id): string
    {
        return "photo-review:{$user->id}:{$id}";
    }

    public function propose(User $user, array $args): array
    {
        $grant = $this->connection->reviewGrant($user);
        abort_unless($this->connection->adminPhotos($user, $grant), 403);
        abort_unless(RateLimiter::attempt('photo-propose:'.$user->id, 12, fn () => true), 429);
        $input = $this->photos->validate($args, [
            'action' => ['required', 'string', 'in:approve,add,remove,consolidate,group'],
            'label' => ['required_if:action,add,remove', 'prohibited_unless:action,add,remove', 'string', 'regex:/^[a-z0-9-]+$/D', 'max:120'],
            'files' => ['sometimes', 'array', 'list', 'min:1', 'max:200'],
            'files.*' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'after' => ['sometimes', 'string', 'ulid'],
        ]);
        $action = $input['action'];
        $tag = in_array($action, ['add', 'remove'], true) ? MediaTag::where('slug', $input['label'])->firstOrFail() : null;
        $status = $action === 'approve' ? 'pending' : 'approved';
        abort_if(isset($input['status']) && $input['status'] !== $status, 422);
        $query = $this->photos->query($user, [...$input, 'status' => $status]);
        if (isset($input['files'])) {
            $query->whereIn('media.ulid', $input['files']);
        }
        if (isset($input['after'])) {
            $query->where('media.ulid', '>', $input['after']);
        }
        if ($tag) {
            $query->whereHas('tags', fn ($q) => $q->where('media_tags.id', $tag->id), $action === 'add' ? '<' : '>=', 1);
        } elseif ($action === 'consolidate') {
            abort_if(config('media.deduplicate_originals'), 409);
            $query->whereIn('media.id', $this->cleanup->candidates()->select('media.id'));
        } elseif ($action === 'group') {
            $query->whereIn('media.id', app(PhotoVersionGroups::class)->pending()->select('media.id'));
        }
        $max = $tag ? 2000 : ($action === 'approve' ? 24 : 60);
        $rows = $query->orderBy('media.ulid')->limit($max + 1)->get();
        $page = $rows->take($max);
        $selected = $page->filter(fn ($m) => $action !== 'approve' || $m->canBatchApproveEventPhoto());
        $result = ['action' => $action, 'matched' => $selected->count(), 'skipped' => $page->count() - $selected->count(),
            'bytes' => (int) $selected->sum('size_bytes'), 'next_after' => $rows->count() > $max ? $page->last()->ulid : null];
        if ($selected->isEmpty()) {
            return $result;
        }

        $id = (string) Str::uuid();
        $expiry = $this->connection->reviewExpiry();
        $plan = ['id' => $id, 'grant' => $grant, 'action' => $action, 'tag' => $tag?->id, 'slug' => $tag?->slug, 'name' => $tag?->name,
            'expires' => $expiry->timestamp, 'files' => $selected->mapWithKeys(fn ($m) => [$m->id => $this->stamp($m)])->all()];
        $this->audit($user, $plan, 'proposed', array_keys($plan['files']));
        Cache::put($this->key($user, $id), $plan, $expiry);

        return [...$result, 'review_url' => route('upload-agent.photos', $id), 'expires_at' => $expiry->toIso8601String()];
    }

    private function stamp(Media $photo): string
    {
        return hash('sha256', serialize([$photo->ulid, $photo->event_id, $photo->user_id, $photo->original_filename,
            $photo->reviewVersion(), $photo->disk, $photo->size_bytes, $photo->original_object_id, $photo->reviewed_object_id,
            $photo->moderation_status->value, $photo->submitted_at?->timestamp, $photo->getRawOriginal('updated_at')]));
    }

    public function plan(User $user, string $id): array
    {
        $plan = Cache::get($this->key($user, $id));
        abort_unless($plan && $plan['expires'] > now()->timestamp && $this->connection->adminPhotos($user, $plan['grant']), 409);

        return $plan;
    }

    public function rows(User $user, array $plan, array $ids, bool $lock = false)
    {
        $q = $this->photos->query($user)->whereKey($ids)->orderBy('media.id');
        $tagId = $plan['tag'];
        if ($tagId) {
            $tag = MediaTag::whereKey($tagId)->when($lock, fn ($q) => $q->lockForUpdate())->first();
            abort_unless($tag && $tag->slug === $plan['slug'] && $tag->name === $plan['name'], 409);
        }
        $rows = $q->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        abort_unless(count($ids) === $rows->count(), 409);
        if ($tagId) {
            $existing = DB::table('media_tag_assignments')->where('media_tag_id', $tagId)->whereIntegerInRaw('media_id', $ids)
                ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('media_id');
            abort_unless($existing->count() === ($plan['action'] === 'add' ? 0 : count($ids)), 409);
        }

        return collect($ids)->map(function ($id) use ($plan, $rows) {
            $m = $rows->get($id);
            abort_unless($plan['files'][$id] === $this->stamp($m), 409);
            abort_if($plan['action'] === 'approve' && ! $m->canBatchApproveEventPhoto(), 409);

            return $m;
        });
    }

    public function apply(User $user, array $plan, int $step): int
    {
        $ids = array_keys($plan['files']);
        abort_if(! isset($ids[$step]) || ($plan['tag'] && $step !== 0), 422);
        $ids = $plan['tag'] ? $ids : [$ids[$step]];
        // Claim a step once across tabs. A lost response requires a new proposal.
        abort_unless(Cache::add($this->key($user, $plan['id']).":used:$step", true, now()->addMinutes(11)), 409);
        $action = $plan['action'];
        $guard = function () use ($user, $plan, $ids) {
            $actor = User::lockForUpdate()->findOrFail($user->id);
            $this->plan($actor, $plan['id']);
            $rows = $this->rows($actor, $plan, $ids, true);
            $this->audit($actor, $plan, 'applied', $ids);

            return $rows->first();
        };
        try {
            if (in_array($action, ['consolidate', 'group'], true)) {
                $photo = $this->rows($user, $plan, $ids)->first();
                if ($action === 'consolidate') {
                    $ok = $this->cleanup->check($photo, true, $guard);
                } else {
                    $candidate = app(PhotoVersionGroups::class)->pending()->whereKey($photo->id)->exists();
                    $ok = $candidate && app(ReviewedPhotoFingerprint::class)->verify($photo, $guard);
                }
                abort_unless($ok, 409);
            } else {
                DB::transaction(function () use ($ids, $guard, $user, $plan, $action) {
                    if ($action === 'approve') {
                        $owner = Media::whereKey($ids[0])->value('user_id');
                        User::withTrashed()->whereKey($owner)->lockForUpdate()->firstOrFail();
                    }
                    $photo = $guard();
                    if ($action === 'approve') {
                        abort_unless(app(MediaModerationService::class)->approve($photo, $user, 'Confirmed admin photo review'), 409);

                        return;
                    }
                    foreach (array_chunk($ids, 400) as $chunk) {
                        $pivot = DB::table('media_tag_assignments');
                        if ($action === 'add') {
                            $pivot->insert(array_map(fn ($id) => ['media_tag_id' => $plan['tag'], 'media_id' => $id], $chunk));
                        } else {
                            $pivot->where('media_tag_id', $plan['tag'])->whereIntegerInRaw('media_id', $chunk)->delete();
                        }
                    }
                });
            }
        } catch (\Throwable $error) {
            $this->audit($user, $plan, 'failed', $ids);
            throw $error;
        }

        return count($ids);
    }

    private function audit(User $user, array $plan, string $phase, array $ids): void
    {
        $audit = AuthAuditLog::create(['user_id' => $user->id, 'acting_user_id' => $user->id,
            'event' => 'agent_photo_'.$phase, 'auth_method' => 'admin', 'succeeded' => $phase !== 'failed',
            'metadata' => ['action' => $plan['action'], 'count' => count($ids), 'tag_id' => $plan['tag'],
                'batch' => hash('sha256', $plan['id']), 'media_ids' => $ids]]);
        abort_unless($audit->exists, 500);
    }
}
