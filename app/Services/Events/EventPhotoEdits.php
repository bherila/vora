<?php

namespace App\Services\Events;

use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\EventMediaPin;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Services\Media\MediaDuplicateService;
use App\Services\Media\PhotoVersionGroups;
use App\Support\CaptureTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Mutate only the reviewed, locked selection. No storage writes or transfers of ownership. */
final class EventPhotoEdits
{
    /** @param list<int> $ids */
    public function group(array $ids, int $cover): void
    {
        Media::query()->whereKey($ids)->update([
            'curated_group_ulid' => (string) Str::ulid(),
            'version_cover' => DB::raw('CASE WHEN id = '.(int) $cover.' THEN 1 ELSE 0 END'),
        ]);
    }

    /**
     * Each version becomes its own photo, and stays separate even if the matcher
     * would group it again. The caller holds the transaction, so a failure leaves
     * no group half split.
     *
     * @param  Collection<int, Media>  $photos
     */
    public function separate(Collection $photos): void
    {
        foreach ($photos as $photo) {
            Media::query()->whereKey($photo->id)->update(['curated_group_ulid' => (string) Str::ulid(), 'version_cover' => false]);
        }
    }

    /** @param Collection<int, Media> $photos */
    public function checkMove(User $actor, Collection $photos, Event $destination): void
    {
        $window = app(EventCaptureWindow::class);
        if ($window->appliesTo($destination, $actor)) {
            foreach ($photos as $photo) {
                $window->assertAccepts($destination, $actor, $this->destinationCaptureTime($photo, $destination));
            }
        }

        abort_if(Post::withTrashed()->whereIntegerInRaw('event_media_id', $photos->modelKeys())->exists(), 422,
            __('A selected photo has a discussion. Moving it would share comments with another Event. Leave that photo out.'));
        $owners = $photos->groupBy('user_id');
        $users = User::query()->whereKey($owners->keys()->all())->get()->keyBy('id');
        foreach ($owners as $id => $items) {
            $hashes = $items->pluck('file_hash')->filter()->all();
            $user = $users->get($id);
            abort_unless($user instanceof User, 409, __('An uploader changed. Preview again.'));
            abort_if(app(MediaDuplicateService::class)->exactDuplicateHashes($user, $hashes, MediaPurpose::Event, $destination) !== [],
                422, __('A selected upload already exists in the destination Event.'));
        }
    }

    /** Older Event uploads may only have a resolved capture time. */
    private function destinationCaptureTime(Media $photo, Event $destination): ?CarbonInterface
    {
        return CaptureTime::parse($photo->reported_captured_at, $destination->timezone) ?? $photo->captured_at;
    }

    /** @param Collection<int, Media> $photos */
    public function move(Collection $photos, Event $destination): void
    {
        // A partial group must not keep a link into the old Event. Preserve
        // same-uploader roots only when the root also moved. Keep manual groups.
        $moving = $photos->keyBy('ulid');
        $curated = [];
        $updates = [];
        foreach ($photos as $photo) {
            $root = $photo->photo_group_ulid;
            if ($root !== null && $moving->get($root)?->user_id !== $photo->user_id) {
                $root = null;
            }
            $manual = $photo->curated_group_ulid;
            if ($manual !== null) {
                $curated[$manual] ??= (string) Str::ulid();
            }
            $captured = $this->destinationCaptureTime($photo, $destination);
            $photo->forceFill([
                'event_id' => $destination->id, 'photo_group_ulid' => $root,
                'curated_group_ulid' => $manual === null ? null : $curated[$manual],
                'version_group_ulid' => null, 'version_inherited' => false, 'version_attempted_at' => null,
                'captured_at' => $captured, 'gallery_sort_at' => $captured ?? $photo->created_at,
            ]);
            $updates[] = $photo;
        }
        // Update existing locked records only. A partial model upsert could create an incomplete upload.
        foreach (array_chunk($updates, 100) as $chunk) {
            $ids = array_map(fn (Media $media): int => $media->id, $chunk);
            $bindings = [];
            $sets = [];
            foreach (['photo_group_ulid', 'curated_group_ulid', 'captured_at', 'gallery_sort_at'] as $column) {
                $sets[] = $column.' = CASE id '.str_repeat('WHEN ? THEN ? ', count($chunk)).'END';
                foreach ($chunk as $photo) {
                    $bindings[] = $photo->id;
                    $bindings[] = $photo->getAttributes()[$column] ?? null;
                }
            }
            DB::update('UPDATE media SET '.implode(', ', $sets).',
                event_id = ?, version_group_ulid = NULL, version_inherited = 0, version_attempted_at = NULL, updated_at = ?
                WHERE id IN ('.implode(',', array_fill(0, count($ids), '?')).')', [...$bindings, $destination->id, now(), ...$ids]);
        }
        // A pin belongs to the old Event, and does not return with the photo.
        EventMediaPin::query()->whereIntegerInRaw('media_id', $photos->modelKeys())->delete();
        app(PhotoVersionGroups::class)->queue($photos, reassigned: true);
    }
}
