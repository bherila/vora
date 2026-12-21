<?php

namespace App\Services\Media;

use App\Enums\MediaDerivativeKind;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\LocalPhoto;
use App\Services\Moderation\RestrictionGate;
use App\Support\HideGraph;
use App\Support\MuteGraph;
use App\Support\PerceptualHash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class PhotoDisplayUpgrade
{
    public function __construct(private readonly ReviewedPhotoFingerprint $reader) {}

    public static function eligible(Media $media): bool
    {
        return $media->type === MediaType::Photo && $media->purpose === MediaPurpose::Gallery
            && $media->isReady() && $media->isApprovedContent() && ! $media->trashed()
            && $media->version_group_ulid !== null && ! $media->version_inherited
            && $media->version_hash !== null && $media->version_sha256 !== null && $media->reviewed_object_key !== null
            && $media->version_width > 0 && $media->version_height > 0;
    }

    /** @return Builder<Media> */
    private function visible(User $viewer): Builder
    {
        $query = Media::query()->where('purpose', MediaPurpose::Gallery)->where('type', MediaType::Photo)
            ->where('upload_status', 'ready')->where('moderation_status', ModerationStatus::Approved)
            ->where('version_inherited', false)->whereNotNull('version_hash')->whereNotNull('version_sha256')
            ->whereNotNull('reviewed_object_key')->discoverable($viewer)->viewableBy($viewer)
            ->whereHas('user', fn (Builder $owner) => $owner->active()->whereNotNull('approved_at'));
        MuteGraph::excludeMutedIdentities($query, $viewer->id, 'media.user_id', 'media.character_id');
        // Never show a hidden version's pixels in place of another one's.
        HideGraph::excludeHidden($query, $viewer->id);
        if (app(RestrictionGate::class)->denies($viewer, RestrictionCapability::MediaView)) {
            $query->where('user_id', $viewer->id);
        }
        if ($viewer->explore_include_own === false) {
            $query->where('user_id', '!=', $viewer->id);
        }

        return $query;
    }

    /**
     * One grouped query per listing. A hint only for routing the recipient's
     * own URL. Never persist a choice, identity or access decision.
     *
     * @param  iterable<Media>  $items
     * @return array<string, int>
     */
    public function largest(iterable $items, User $viewer): array
    {
        $keys = [];
        foreach ($items as $item) {
            if (self::eligible($item)) {
                $keys[] = $item->version_group_ulid;
            }
        }
        if ($keys === []) {
            return [];
        }

        return $this->visible($viewer)->whereIn('version_group_ulid', $keys)
            ->groupBy('version_group_ulid')->selectRaw('version_group_ulid, MAX(version_width) AS widest')
            ->pluck('widest', 'version_group_ulid')->all();
    }

    public function jpeg(Media $target, User $viewer, MediaDerivativeKind $kind): ?string
    {
        if (! self::eligible($target) || ! extension_loaded('gd')) {
            return null;
        }
        $candidates = $this->visible($viewer)->where('version_group_ulid', $target->version_group_ulid)
            ->where('version_width', '>', $target->version_width)
            ->whereRaw('version_width * ? = version_height * ?', [$target->version_height, $target->version_width])
            ->orderByDesc('version_width')->orderBy('id')->limit(8)->get();
        $original = null;
        foreach ($candidates as $candidate) {
            $distance = PerceptualHash::hammingDistance($target->version_hash, $candidate->version_hash);
            if ($distance === null || $distance > 2 || ! $viewer->can('view', $candidate)) {
                continue;
            }
            $original ??= $this->render($target, null);
            if ($original === null) {
                return null;
            }
            $better = $this->render($candidate, $kind);
            if ($better === null || ! self::samePixels($original['rgb'], $better['rgb'])) {
                continue;
            }
            // Storage may be slow. Recheck the exact review and access after I/O.
            $fresh = $this->visible($viewer)->whereKey($candidate->id)
                ->where('reviewed_object_key', $candidate->reviewed_object_key)
                ->where('version_sha256', $candidate->version_sha256)->first();
            if ($fresh !== null && $viewer->can('view', $fresh)) {
                return $better['jpeg'];
            }
        }

        return null;
    }

    /** @return array{rgb:string, jpeg:?string}|null */
    private function render(Media $photo, ?MediaDerivativeKind $kind): ?array
    {
        try {
            $read = fn () => $this->reader->read($photo, $photo->reviewed_object_key, static function (string $path) use ($photo, $kind): ?array {
                if (! hash_equals($photo->version_sha256, LocalPhoto::hash($path))) {
                    return null;
                }

                return LocalPhoto::comparison($path, $kind);
            });

            // Only a short-lived server sample of the recipient. No signed
            // URL, donor choice, response or permission is cached.
            return $kind === null ? Cache::remember('photo-sample:v1:'.$photo->version_sha256, 300, $read) : $read();
        } catch (RuntimeException) {
            return null;
        }
    }

    private static function samePixels(string $a, string $b): bool
    {
        $channels = strlen($a) - 4;
        if ($channels < 3 || strlen($a) !== strlen($b) || substr($a, 0, 4) !== substr($b, 0, 4)) {
            return false;
        }
        $squared = 0;
        for ($i = 4; $i < $channels + 4; $i++) {
            $delta = ord($a[$i]) - ord($b[$i]);
            if (abs($delta) > 16) {
                return false;
            }
            $squared += $delta * $delta;
        }

        return $squared <= $channels * 4;
    }
}
