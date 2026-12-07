<?php

namespace Tests\Feature\Media;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Event;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * An administrator can exempt an account's own profile, gallery and Library
 * uploads from review. Event uploads keep their own, separate exemption.
 */
class UploadReviewExemptionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['id' => 100]);
        Notification::fake();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
    }

    private function exempt(array $attributes = []): User
    {
        return User::factory()->approved()->create(['uploads_auto_approved' => true] + $attributes);
    }

    private function upload(User $owner, MediaPurpose $purpose = MediaPurpose::Gallery, bool $video = false, array $attributes = []): Media
    {
        $factory = Media::factory()->for($owner)->pendingUpload();
        $media = ($video ? $factory->video() : $factory)->create(['purpose' => $purpose] + $attributes);
        Storage::disk($media->disk)->put($media->object_key, 'original bytes');

        return $media;
    }

    public function test_flag_defaults_off_and_only_administrators_can_change_it(): void
    {
        $owner = User::factory()->approved()->create();
        $this->assertFalse($owner->fresh()->uploads_auto_approved);

        $this->actingAs($owner)->patchJson('/api/admin/users/'.$owner->id, ['uploads_auto_approved' => true])->assertForbidden();
        $this->patchJson('/api/account', ['uploads_auto_approved' => true])->assertOk();
        $owner->fill(['uploads_auto_approved' => true])->save();
        $this->assertFalse($owner->fresh()->uploads_auto_approved);

        $this->actingAs($this->admin)->patchJson('/api/admin/users/'.$owner->id, ['uploads_auto_approved' => 'yes'])
            ->assertUnprocessable()->assertJsonValidationErrors('uploads_auto_approved');
        $this->patchJson('/api/admin/users/'.$owner->id, ['uploads_auto_approved' => true])
            ->assertOk()->assertJsonPath('data.uploads_auto_approved', true);
        $this->assertTrue($owner->fresh()->uploads_auto_approved);
        $this->patchJson('/api/admin/users/'.$owner->id, ['uploads_auto_approved' => false])
            ->assertOk()->assertJsonPath('data.uploads_auto_approved', false);
    }

    public function test_uploads_still_need_review_without_the_exemption(): void
    {
        $owner = User::factory()->approved()->create();
        $media = $this->upload($owner);

        $this->actingAs($owner)->postJson('/api/media/'.$media->id.'/complete', ['uploads_auto_approved' => true, 'moderation_status' => 'approved'])->assertOk();

        $this->assertSame(ModerationStatus::Pending, $media->fresh()->moderation_status);
        $this->assertNull($media->fresh()->reviewed_object_key);
    }

    public function test_exempt_gallery_photo_is_approved_from_an_immutable_copy_and_announced(): void
    {
        $owner = $this->exempt();
        $media = $this->upload($owner, attributes: ['announce_on_approval' => true]);

        $this->actingAs($owner)->postJson('/api/media/'.$media->id.'/complete')->assertOk();

        $media->refresh();
        $this->assertTrue($media->isApprovedContent());
        $this->assertNull($media->moderated_by_user_id);
        $this->assertSame('Automatically approved: administrator enabled upload approval exemption.', $media->moderation_notes);
        $this->assertSame('original bytes', Storage::disk('photos')->get($media->reviewed_object_key));
        $this->assertTrue(Post::query()->where('is_announcement', true)->whereKey($media->canonical_post_id)->exists());

        $viewer = User::factory()->approved()->create();
        $this->actingAs($viewer)->getJson('/api/media/by-ulid/'.$media->ulid)->assertOk();
    }

    public function test_exempt_profile_picture_and_library_uploads_are_approved(): void
    {
        $owner = $this->exempt(['library_enabled' => true]);
        $picture = $this->upload($owner, MediaPurpose::ProfilePicture);
        $library = $this->upload($owner, MediaPurpose::Library, attributes: ['discoverable' => false, 'announce_on_approval' => false]);

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($picture));
        $this->assertTrue(app(MediaUploadService::class)->completeUpload($library));

        $this->assertTrue($picture->fresh()->isApprovedContent());
        $this->assertTrue($library->fresh()->isApprovedContent());
    }

    public function test_exempt_video_is_approved_from_its_reviewed_copy(): void
    {
        $media = $this->upload($this->exempt(), video: true);

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $media->refresh();
        $this->assertTrue($media->isApprovedContent());
        $this->assertSame($media->reviewed_object_key, $media->playbackObjectKey());
        $this->assertSame('original bytes', Storage::disk('s3')->get($media->reviewed_object_key));
    }

    public function test_an_unverified_email_keeps_uploads_in_review(): void
    {
        $media = $this->upload($this->exempt(['email_verified_at' => null]));

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $this->assertSame(ModerationStatus::Pending, $media->fresh()->moderation_status);
    }

    public function test_the_exemption_does_not_cover_event_uploads(): void
    {
        config(['instance.modules.events' => true]);
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $media = $this->upload($this->exempt(), MediaPurpose::Event, attributes: [
            'event_id' => $event->id, 'discoverable' => false, 'announce_on_approval' => false,
        ]);

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $this->assertSame(ModerationStatus::Pending, $media->fresh()->moderation_status);
    }

    public function test_pages_tell_the_upload_dialog_whether_review_is_skipped(): void
    {
        $this->assertTrue($this->bootstrap($this->exempt())['uploadsSkipReview']);
        $this->assertFalse($this->bootstrap(User::factory()->approved()->create())['uploadsSkipReview']);
    }

    /** @return array<string, mixed> */
    private function bootstrap(User $user): array
    {
        $html = (string) $this->actingAs($user)->get('/explore')->assertOk()->getContent();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
