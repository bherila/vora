<?php

namespace App\Mcp\Code;

use App\Enums\MediaType;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\Media\PhotoConsolidation;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

final class PhotoStorage
{
    public function __construct(private PhotoConsolidation $service) {}

    public function report(AdminPhotos $photos, User $actor, array $args): array
    {
        $data = Validator::make($args, [
            'mode' => ['required', 'string', 'in:summary,active,retired,verify_pair'],
            'file' => ['required_if:mode,verify_pair', 'prohibited_unless:mode,verify_pair', 'ulid'],
            'after' => ['sometimes', 'integer', 'min:0', 'max:9007199254740991'],
        ])->validate();
        abort_if(array_diff_key($args, $data), 422);
        $rows = $photos->query($actor, ['status' => 'approved']);
        $originals = MediaObject::where('disk', MediaType::Photo->disk())->where('kind', 'original');
        $retired = (clone $originals)->whereNotNull('retired_at');
        $candidates = $this->service->candidates()->whereIn('media.id', (clone $rows)->select('media.id'));
        if ($data['mode'] === 'summary') {
            return [
                'approved' => $rows->count(),
                'pending' => $photos->query($actor, ['status' => 'pending'])->count(),
                'grouped' => (clone $rows)->whereNotNull('version_group_ulid')->count(),
                'groups' => (clone $rows)->distinct()->count('version_group_ulid'),
                'combined' => (clone $rows)->whereColumn('original_object_id', 'reviewed_object_id')->count(),
                'candidates' => $candidates->count(),
                'candidate_bytes' => (int) $candidates->sum('media.size_bytes'),
                'retired_uploads' => $retired->count(),
                'retired_bytes' => (int) $retired->sum('size'),
                'awaiting_deletion' => $originals->whereNotNull('delete_after')->count(),
                'hourly_enabled' => (bool) config('media.consolidate_approved'),
                'cross_account_dedup' => (bool) config('media.deduplicate_originals'),
            ];
        }
        abort_unless(RateLimiter::attempt('photo-storage:'.$actor->id, 30, fn () => true), 429);
        if ($data['mode'] === 'verify_pair') {
            $photo = $candidates->where('media.ulid', $data['file'])->first();
            try {
                return ['eligible' => $photo && $this->service->check($photo)];
            } catch (\Throwable) {
                return ['eligible' => false, 'verification_failed' => true];
            }
        }
        $old = $data['mode'] === 'retired';
        $items = ($old ? $retired : $rows->whereNotNull('reviewed_object_id'))->where('id', '>', $data['after'] ?? 0)->orderBy('id')->limit(11)->get();
        $page = $items->take(10);
        $present = $missing = $unknown = 0;
        foreach ($page as $item) {
            try {
                $key = $old ? $item->key : $item->reviewed_object_key;
                if (Storage::disk($item->disk)->getDriver()->fileExists($key)) {
                    $present++;
                } else {
                    $missing++;
                }
            } catch (\Throwable) {
                $unknown++;
            }
        }

        return ['present' => $present, 'missing' => $missing, 'unknown' => $unknown, 'next_after' => $items->count() > 10 ? $page->last()->id : null];
    }
}
