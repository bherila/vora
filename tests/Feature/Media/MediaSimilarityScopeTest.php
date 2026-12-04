<?php

namespace Tests\Feature\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\HlsService;
use App\Services\Media\MediaDuplicateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Near-duplicate flags (photo blockhash, PDQ, video content id and perceptual
 * matches) compare an item only with the owner's media in the same
 * destination: gallery with gallery, Library with the owner's own uploads in
 * their Library. Event photos and profile pictures are never flagged.
 */
class MediaSimilarityScopeTest extends TestCase
{
    use RefreshDatabase;

    private MediaDuplicateService $service;

    private string $blockhash;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        $this->service = app(MediaDuplicateService::class);
        $this->blockhash = base64_encode(str_repeat("\x00", 32));
    }

    private function owner(): User
    {
        return User::factory()->approved()->create(['library_enabled' => true]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function photo(User $owner, array $attributes = []): Media
    {
        return Media::factory()->for($owner)->approved()->create([
            'perceptual_hash' => $this->blockhash, 'pdq_hash' => str_repeat('0', 64), 'upload_status' => 'ready', ...$attributes,
        ]);
    }

    private function inLibrary(User $owner, Media $media): Media
    {
        $owner->libraryItems()->create(['media_id' => $media->id, 'source' => $media->user_id === $owner->id ? 'upload' : 'saved']);

        return $media;
    }

    private function event(User $member): Event
    {
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $event->members()->attach($member->id);

        return $event;
    }

    public function test_a_gallery_photo_is_compared_only_with_the_owners_gallery(): void
    {
        $owner = $this->owner();
        $this->photo($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $this->event($owner)->id]);
        $this->inLibrary($owner, $this->photo($owner, ['purpose' => MediaPurpose::Library]));
        $fresh = $this->photo($owner, ['upload_status' => 'pending']);

        $this->service->flagPerceptualDuplicate($fresh);
        $this->assertNull($fresh->fresh()->duplicate_of_media_id);

        $gallery = $this->photo($owner);
        $later = $this->photo($owner, ['upload_status' => 'pending']);
        $this->service->flagPerceptualDuplicate($later);
        $this->assertSame($gallery->id, $later->fresh()->duplicate_of_media_id);
    }

    public function test_a_library_upload_is_flagged_against_the_library_and_not_the_gallery(): void
    {
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://example.test/view');
        });
        $owner = $this->owner();
        $payload = ['type' => 'photo', 'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size' => 8, 'perceptual_hash' => $this->blockhash];

        // Only a gallery photo with these looks: not in the Library, not flagged.
        $this->photo($owner);
        $first = $this->actingAs($owner)->postJson('/api/library/uploads', $payload)->assertCreated()->json('data.id');
        $this->assertNull(Media::findOrFail($first)->duplicate_of_media_id);

        $inLibrary = $this->inLibrary($owner, $this->photo($owner, ['purpose' => MediaPurpose::Library]));
        $second = $this->actingAs($owner)->postJson('/api/library/uploads', $payload)->assertCreated()->json('data.id');
        $this->assertSame($inLibrary->id, Media::findOrFail($second)->duplicate_of_media_id);
    }

    public function test_event_photos_and_profile_pictures_are_never_flagged(): void
    {
        $owner = $this->owner();
        $event = $this->event($owner);
        $this->photo($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);
        $eventPhoto = $this->photo($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);
        $avatar = $this->photo($owner, ['purpose' => MediaPurpose::ProfilePicture]);

        foreach ([$eventPhoto, $avatar] as $media) {
            $this->service->flagPerceptualDuplicate($media);
            $this->service->flagPdqDuplicate($media);
            $this->assertNull($media->fresh()->duplicate_of_media_id);
        }
    }

    public function test_pdq_never_flags_a_newer_gallery_photo_against_an_older_library_upload(): void
    {
        $owner = $this->owner();
        $libraryUpload = $this->inLibrary($owner, $this->photo($owner, ['purpose' => MediaPurpose::Library]));
        // A newer gallery photo the owner also saved to their Library: it is in
        // the Library's scope, but the Library upload is not in the gallery's.
        $galleryPhoto = $this->inLibrary($owner, $this->photo($owner));

        $this->service->flagPdqDuplicate($libraryUpload);

        $this->assertNull($galleryPhoto->fresh()->duplicate_of_media_id);
        $this->assertNull($libraryUpload->fresh()->duplicate_of_media_id);
    }

    /** @param  array<string, mixed>  $attributes */
    private function video(User $owner, string $contentId, ?array $similar, array $attributes = []): Media
    {
        return Media::factory()->for($owner)->video()->approved()->create([
            'hls_content_id' => $contentId, 'hls_similar_content_ids' => $similar, 'upload_status' => 'ready', ...$attributes,
        ]);
    }

    public function test_a_video_named_in_the_transcoders_matches_is_flagged_newer_to_older(): void
    {
        $owner = $this->owner();
        $original = $this->video($owner, 'sha256:aaa', []);
        $reencode = $this->video($owner, 'sha256:bbb', ['sha256:zzz', 'sha256:aaa']);

        $this->service->flagSimilarVideo($reencode);

        $this->assertSame($original->id, $reencode->fresh()->duplicate_of_media_id);
        $this->assertNull($original->fresh()->duplicate_of_media_id);
    }

    public function test_the_reverse_direction_flags_the_newer_video_when_the_older_resolves_last(): void
    {
        $owner = $this->owner();
        // The older row's content was encoded later, so its list names the newer row.
        $older = $this->video($owner, 'sha256:aaa', ['sha256:bbb']);
        $newer = $this->video($owner, 'sha256:bbb', []);

        $this->service->flagSimilarVideo($older);
        $this->assertSame($older->id, $newer->fresh()->duplicate_of_media_id);
        $this->assertNull($older->fresh()->duplicate_of_media_id);

        // And a newer row whose list names nothing is found from the older one's list.
        $third = $this->video($owner, 'sha256:ccc', null);
        $older->forceFill(['hls_similar_content_ids' => ['sha256:ccc']])->save();
        $this->service->flagSimilarVideo($third);
        $this->assertSame($older->id, $third->fresh()->duplicate_of_media_id);
    }

    public function test_similar_videos_are_never_related_across_owners_or_destinations(): void
    {
        $owner = $this->owner();
        $other = $this->owner();
        $this->video($other, 'sha256:aaa', []);
        $this->video($owner, 'sha256:ccc', [], ['purpose' => MediaPurpose::Event, 'event_id' => $this->event($owner)->id]);
        $fresh = $this->video($owner, 'sha256:bbb', ['sha256:aaa', 'sha256:ccc']);

        $this->service->flagSimilarVideo($fresh);

        $this->assertNull($fresh->fresh()->duplicate_of_media_id);
    }

    public function test_an_existing_flag_is_never_overwritten(): void
    {
        $owner = $this->owner();
        $first = $this->video($owner, 'sha256:aaa', []);
        $second = $this->video($owner, 'sha256:bbb', []);
        $third = $this->video($owner, 'sha256:ccc', ['sha256:bbb'], ['duplicate_of_media_id' => $first->id]);

        $this->service->flagSimilarVideo($third);

        $this->assertSame($first->id, $third->fresh()->duplicate_of_media_id);
        $this->assertNull($second->fresh()->duplicate_of_media_id);
    }

    public function test_resolving_a_video_caches_the_transcoders_perceptual_matches_and_flags(): void
    {
        Storage::fake('hls');
        $owner = $this->owner();
        $original = $this->video($owner, 'sha256:aaa', []);
        $fresh = Media::factory()->for($owner)->video()->approved()->create(['upload_status' => 'ready']);
        Storage::disk('hls')->put('mappings/'.$fresh->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:bbb']));
        Storage::disk('hls')->put('by-id/sha256:bbb/metadata.json', json_encode(['contentId' => 'sha256:bbb', 'perceptualMatches' => [
            ['contentId' => 'sha256:aaa', 'similarity' => 0.93],
            ['contentId' => 'sha256:bbb', 'similarity' => 1.0],
            ['contentId' => '../escape', 'similarity' => 0.9],
            ['similarity' => 0.9],
        ]]));

        $hls = app(HlsService::class);
        $this->assertTrue($hls->ensureResolved($fresh));
        // Resolving reads the mapping only; the matches come from the backfill.
        $this->assertNull($fresh->fresh()->hls_similarity_checked_at);
        $this->assertNull($fresh->fresh()->duplicate_of_media_id);
        $this->assertTrue($hls->backfillPerceptualMatches($fresh->fresh()));

        $fresh->refresh();
        $this->assertSame(['sha256:aaa'], $fresh->hls_similar_content_ids);
        $this->assertSame($original->id, $fresh->duplicate_of_media_id);
    }

    public function test_metadata_without_perceptual_matches_is_recorded_as_unknown_not_empty(): void
    {
        Storage::fake('hls');
        $owner = $this->owner();
        $older = Media::factory()->for($owner)->video()->approved()->create(['upload_status' => 'ready']);
        $empty = Media::factory()->for($owner)->video()->approved()->create(['upload_status' => 'ready']);
        Storage::disk('hls')->put('mappings/'.$older->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:old']));
        Storage::disk('hls')->put('by-id/sha256:old/metadata.json', json_encode(['contentId' => 'sha256:old']));
        Storage::disk('hls')->put('mappings/'.$empty->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:new']));
        Storage::disk('hls')->put('by-id/sha256:new/metadata.json', json_encode(['contentId' => 'sha256:new', 'perceptualMatches' => []]));

        $hls = app(HlsService::class);
        $hls->ensureResolved($older);
        $hls->ensureResolved($empty);
        $hls->backfillPerceptualMatches($older->fresh());
        $hls->backfillPerceptualMatches($empty->fresh());

        $this->assertNull($older->fresh()->hls_similar_content_ids);
        $this->assertSame([], $empty->fresh()->hls_similar_content_ids);
        $this->assertSame(MediaType::Video, $empty->fresh()->type);
    }
}
