<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\Chat\ChatService;
use App\Services\FileStorageService;
use App\Services\Media\AccountStorageUsage;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaObjectService;
use App\Services\Media\MediaResponseService;
use App\Services\Media\MediaService;
use App\Services\Media\VerifiedOriginals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class VerifiedOriginalsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        config([
            'media.deduplicate_originals' => false, 'media.deduplicate_videos' => false,
            'media.reviewed_key_prefix' => 'videos', 'media.thumbnail_disk' => 'photos',
        ]);
    }

    /** @param array<string,mixed> $attributes */
    private function upload(string $bytes, array $attributes = [], bool $video = false): Media
    {
        $factory = Media::factory()->approved();
        $item = ($video ? $factory->video() : $factory)->preparedForReview()->create([
            'size_bytes' => strlen($bytes),
            ...$attributes,
        ]);
        Storage::disk($item->disk)->put($item->object_key, $bytes);
        Storage::disk($item->disk)->put($item->reviewed_object_key, $bytes);

        return $item;
    }

    private function enable(): void
    {
        config(['media.deduplicate_originals' => true]);
        $this->artisan('media:deduplicate-originals --enable')->assertSuccessful();
    }

    public function test_chat_photo_uses_the_same_verified_original_and_drops_the_second_snapshot(): void
    {
        $gallery = $this->upload('same');
        $chat = $this->upload('same', ['purpose' => 'chat']);
        $worker = app(VerifiedOriginals::class);
        $this->assertTrue($worker->verify($gallery));
        $this->assertTrue($worker->verify($chat));
        $this->assertSame($gallery->fresh()->original_object_id, $chat->fresh()->original_object_id);
        $this->assertSame($gallery->fresh()->original_object_id, $chat->fresh()->reviewed_object_id);
    }

    public function test_sharing_storage_with_a_chat_attachment_preserves_gallery_access_rules_and_independent_quota(): void
    {
        config(['instance.modules.chat' => true, 'instance.modules.galleries' => true]);
        User::factory()->admin()->create();
        $sender = User::factory()->approved()->create();
        $recipient = User::factory()->approved()->create();
        $owner = User::factory()->approved()->create();
        foreach ([[$sender, $recipient], [$recipient, $sender]] as [$a, $b]) {
            FollowRequest::create([
                'requester_id' => $a->id, 'recipient_id' => $b->id,
                'status' => FollowRequest::STATUS_ACCEPTED, 'responded_at' => now(),
            ]);
        }
        $gallery = $this->upload('same', ['user_id' => $owner->id, 'audience' => Audience::SpecificPeople]);
        $chat = $this->upload('same', ['user_id' => $sender->id, 'purpose' => 'chat']);
        foreach ([$gallery, $chat] as $row) {
            app(MediaObjectService::class)->signed($row, 10);
        }

        $this->enable();
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        $this->assertNotSame($gallery->fresh()->original_object_id, $chat->fresh()->original_object_id);
        $this->travel(12)->minutes();
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 2')->assertSuccessful();
        $gallery->refresh();
        $chat->refresh();
        $this->assertSame($gallery->original_object_id, $chat->original_object_id);
        $this->assertSame($gallery->original_object_id, $chat->reviewed_object_id);

        $service = app(ChatService::class);
        $thread = $service->conversationBetween($sender, $recipient);
        $message = $service->send($sender, $thread, (string) Str::ulid(), 'Private photo', $chat->ulid);
        $service->markRead($recipient, $thread, $message);
        $url = "/api/chat/messages/{$message->ulid}";
        $this->actingAs($recipient)->getJson("$url/links")->assertOk()->assertJsonCount(0, 'data.links');
        $this->get("$url/photo")->assertOk()->assertStreamedContent('same');
        $this->actingAs($owner)->getJson("$url/links")->assertNotFound();
        foreach ([$owner, $sender] as $account) {
            $this->assertSame(4, app(AccountStorageUsage::class)->forUser($account)['used_bytes']);
        }

        $this->travel(13)->hours();
        $this->artisan('chat:purge-expired --apply')->expectsOutput('Purged 1 expired messages.')->assertSuccessful();
        $this->assertModelMissing($chat);
        $this->assertSame('same', Storage::disk('photos')->get($gallery->fresh()->object_key));
        $this->assertSame(4, app(AccountStorageUsage::class)->forUser($owner)['used_bytes']);
        $this->assertSame(0, app(AccountStorageUsage::class)->forUser($sender)['used_bytes']);
        $this->artisan('media:reconcile-objects')->assertSuccessful();
    }

    public function test_opt_in_requires_clean_reconciliation_and_sweep_is_bounded(): void
    {
        $a = $this->upload('photo');
        $b = $this->upload('photo');
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('disabled')->assertSuccessful();
        $this->assertSame($a->object_key, $a->fresh()->object_key);
        config(['media.deduplicate_originals' => true]);
        $this->artisan('media:deduplicate-originals')->assertFailed();
        Storage::disk('photos')->put('uploads/stray', 'unknown');
        $this->artisan('media:deduplicate-originals --enable')->expectsOutputToContain('drift')->assertFailed();
        $this->artisan('media:deduplicate-originals')->assertFailed();
        Storage::disk('photos')->delete('uploads/stray');
        $this->enable();
        $this->artisan('media:deduplicate-originals --limit=1')->expectsOutputToContain('Verified 1')->assertSuccessful();
        $this->assertNotSame($a->object_key, $a->fresh()->object_key);
        $this->assertSame($b->object_key, $b->fresh()->object_key);
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 1')->assertSuccessful();
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        $this->artisan('media:reconcile-objects')->assertSuccessful();
    }

    public function test_changed_bucket_needs_a_fresh_check_and_older_oversize_rows_do_not_block_the_sweep(): void
    {
        $old = $this->upload('older file');
        $small = $this->upload('photo');
        $this->enable();
        config(['filesystems.disks.photos.bucket' => 'another-test-bucket', 'media.photo.max_bytes' => 5]);
        $this->artisan('media:deduplicate-originals')->assertFailed();
        $this->enable();
        $this->artisan('media:deduplicate-originals --limit=1')->expectsOutputToContain('Verified 1')->assertSuccessful();
        $this->assertSame($old->original_object_id, $old->fresh()->original_object_id);
        $this->assertNotSame($small->original_object_id, $small->fresh()->original_object_id);
    }

    public function test_client_hash_is_irrelevant_and_quota_privacy_and_reviewed_copies_remain_independent(): void
    {
        $claim = str_repeat('a', 64);
        $a = $this->upload('photo', ['file_hash' => $claim]);
        $b = $this->upload('photo', ['audience' => Audience::SpecificPeople, 'title' => 'Private']);
        $different = $this->upload('other', ['file_hash' => $claim]);
        $this->assertNotSame($a->user_id, $b->user_id);
        $this->assertNotSame($a->original_object_id, $b->original_object_id);
        $this->enable();
        $this->travel(1)->minute();
        $this->artisan('media:deduplicate-originals')->assertSuccessful();

        $aNow = $a->fresh();
        $bNow = $b->fresh();
        $shared = MediaObject::findOrFail($aNow->original_object_id);
        $this->assertTrue($shared->shareable());
        $this->assertSame(hash('sha256', 'photo'), $shared->sha256);
        $this->assertSame($shared->id, $bNow->original_object_id);
        $this->assertNotSame($shared->id, $different->fresh()->original_object_id);
        $this->assertSame($a->reviewed_object_id, $aNow->reviewed_object_id);
        $this->assertSame($b->reviewed_object_id, $bNow->reviewed_object_id);
        $this->assertNotSame($aNow->playbackObjectKey(), $bNow->playbackObjectKey());
        $this->assertSame($b->title, $bNow->title);
        $this->assertTrue($b->updated_at->equalTo($bNow->updated_at));
        $this->assertSame(Audience::SpecificPeople, $bNow->audience);
        $this->assertArrayNotHasKey('object_key', $bNow->toArray());
        foreach ([$aNow, $bNow] as $owner) {
            $this->assertSame(5, app(AccountStorageUsage::class)->forUser($owner->user)['used_bytes']);
        }
        Storage::disk('photos')->assertMissing([$a->object_key, $b->object_key]);
        app(MediaService::class)->delete($aNow);
        Storage::disk('photos')->assertExists([$shared->key, $bNow->reviewed_object_key]);
        app(MediaService::class)->delete($bNow);
        Storage::disk('photos')->assertMissing($shared->key);
        $this->assertNull($shared->fresh()->dedup_identity);
    }

    public function test_expiry_and_reviewed_byte_equality_are_required(): void
    {
        $a = $this->upload('photo');
        app(MediaObjectService::class)->signed($a, 10);
        $this->enable();
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        $this->assertFalse(app(VerifiedOriginals::class)->verify($a));
        $this->travel(12)->minutes();
        Storage::disk('photos')->put($a->object_key, 'other');
        $this->artisan('media:deduplicate-originals')->assertFailed();
        $this->assertSame($a->original_object_id, $a->fresh()->original_object_id);
        Storage::disk('photos')->put($a->object_key, 'photo');
        $this->travel(61)->minutes();
        $this->artisan('media:deduplicate-originals')->assertSuccessful();
        $this->assertNotSame($a->original_object_id, $a->fresh()->original_object_id);
    }

    public function test_failed_copy_verification_keeps_original_and_discards_staged_key(): void
    {
        $a = $this->upload('photo');
        $this->enable();
        $this->partialMock(FileStorageService::class, function ($storage): void {
            $storage->shouldReceive('copyOriginalOnce')->once()->andReturnUsing(
                fn (string $source, MediaObject $target): bool => Storage::disk($target->disk)->put($target->key, 'other')
            );
        });
        $this->artisan('media:deduplicate-originals')->assertFailed();
        $this->assertSame($a->object_key, $a->refresh()->object_key);
        $this->assertSame('photo', Storage::disk('photos')->get($a->object_key));
        $this->assertSame([], Storage::disk('photos')->allFiles(MediaObject::VERIFIED_PREFIX));
        $this->assertSame(0, MediaObject::whereNotNull('dedup_identity')->count());
    }

    public function test_racing_put_renewal_prevents_publication_even_after_readback(): void
    {
        $a = $this->upload('photo');
        $this->enable();
        $this->partialMock(FileStorageService::class, function ($storage) use ($a): void {
            $storage->shouldReceive('copyOriginalOnce')->once()->andReturnUsing(
                function (string $source, MediaObject $target) use ($a): bool {
                    app(MediaObjectService::class)->signed($a, 30);

                    return Storage::disk($target->disk)->copy($source, $target->key);
                }
            );
        });
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        $this->assertSame($a->original_object_id, $a->fresh()->original_object_id);
        Storage::disk('photos')->assertExists($a->object_key);
        $this->assertSame([], Storage::disk('photos')->allFiles(MediaObject::VERIFIED_PREFIX));
    }

    public function test_takedown_includes_retained_rows_and_fences_new_attachments_even_after_disabling_sweep(): void
    {
        $a = $this->upload('photo');
        $b = $this->upload('photo');
        $unrelated = $this->upload('other');
        $this->enable();
        $this->artisan('media:deduplicate-originals')->assertSuccessful();
        config(['media.deduplicate_originals' => false]);
        $b->refresh()->delete();
        app(MediaModerationService::class)->reject($a, User::factory()->admin()->create(), 'Moderation note');
        $this->assertTrue($a->isRejected());
        $this->assertTrue($b->refresh()->isRejected());
        $this->assertNull($b->moderation_notes);
        $this->assertTrue($unrelated->fresh()->isApprovedContent());
        $this->assertNull($a->reviewed_object_id);
        $this->assertNull($b->reviewed_object_id);
        $this->assertFalse(MediaObject::findOrFail($a->original_object_id)->shareable());
        $this->assertSame(route('media.asset', [$a->ulid, 'original'], false), app(MediaResponseService::class)->extras($a)['url']);
        $this->expectException(\LogicException::class);
        Media::factory()->create(['object_key' => $a->object_key]);
    }

    public function test_multipart_video_uses_measured_bytes_and_retains_per_output_hls_until_takedown(): void
    {
        $a = $this->upload('video', ['hls_content_id' => 'same', 'file_hash' => str_repeat('a', 64)], true);
        $b = $this->upload('video', ['hls_content_id' => 'same', 'file_hash' => str_repeat('b', 64)], true);
        $other = $this->upload('other', ['hls_content_id' => 'same', 'file_hash' => str_repeat('a', 64)], true);
        $this->enable();
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        config(['media.deduplicate_videos' => true, 'media.hls_keks' => []]);
        $this->artisan('media:deduplicate-originals --enable')->assertFailed();
        config(['media.hls_keks' => ['ephemeral' => random_bytes(32)]]);
        $this->artisan('media:deduplicate-originals')->assertFailed();
        $this->enable();
        $this->artisan('media:deduplicate-originals')->assertSuccessful();
        $this->assertSame($a->refresh()->original_object_id, $b->refresh()->original_object_id);
        $this->assertNotSame($a->original_object_id, $other->refresh()->original_object_id);
        $this->assertSame('same', $b->hls_content_id);
        Storage::disk('hls')->put('by-id/same/keys/test.json', 'wrapped');
        app(MediaModerationService::class)->reject($b, User::factory()->admin()->create());
        $this->assertNull($a->refresh()->hls_content_id);
        $this->assertNull($b->hls_content_id);
        $this->assertSame('same', $other->refresh()->hls_content_id);
        Storage::disk('hls')->assertExists('by-id/same/keys/test.json');
    }

    public function test_consolidation_is_bounded_reference_aware_and_survives_rejection(): void
    {
        $first = $this->upload('first');
        $second = $this->upload('second');
        $key = $first->object_key;
        $this->artisan('media:consolidate-approved --dry-run')->expectsOutputToContain('eligible=2 bytes=11')->assertSuccessful();
        $this->assertSame($key, $first->fresh()->object_key);
        $this->artisan('media:consolidate-approved --apply --limit=1')->assertSuccessful();
        $this->assertSame($first->reviewed_object_id, $first->fresh()->original_object_id);
        $this->assertSame($second->object_key, $second->fresh()->object_key);
        Storage::disk('photos')->assertMissing($key);
        $this->artisan('media:consolidate-approved --apply')->assertSuccessful();
        $this->artisan('media:consolidate-approved --apply')->expectsOutputToContain('eligible=0 bytes=0')->assertSuccessful();
        $moderation = app(MediaModerationService::class);
        $admin = User::factory()->admin()->create();
        $moderation->reject($first->refresh(), $admin);
        $this->assertSame('first', Storage::disk('photos')->get($first->fresh()->playbackObjectKey()));
        $this->assertTrue($moderation->approve($first->refresh(), $admin));
        $this->assertSame('first', Storage::disk('photos')->get($first->fresh()->playbackObjectKey()));
    }

    public function test_consolidation_excludes_pending_video_live_retained_leased_and_mismatched_items(): void
    {
        $this->upload('pending', ['moderation_status' => 'pending']);
        $this->upload('video', [], true);
        $this->upload('live', ['live_object_key' => 'live.mov', 'live_disk' => 's3']);
        $this->upload('retained')->delete();
        $leased = $this->upload('leased');
        app(MediaObjectService::class)->signed($leased, 30);
        $wrong = $this->upload('wrong');
        Storage::disk('photos')->put($wrong->reviewed_object_key, 'other');
        $missing = $this->upload('missing');
        Storage::disk('photos')->delete($missing->reviewed_object_key);
        $this->artisan('media:consolidate-approved --apply')->expectsOutputToContain('eligible=0 bytes=0')->assertFailed();
        $this->assertSame(0, Media::withTrashed()->whereColumn('original_object_id', 'reviewed_object_id')->count());
        Storage::disk('photos')->assertExists([$wrong->object_key, $missing->object_key, $leased->object_key]);
    }

    public function test_consolidation_rechecks_a_renewed_upload_lease_after_streaming(): void
    {
        $item = $this->upload('photo');
        $this->partialMock(FileStorageService::class, function ($storage) use ($item): void {
            $storage->shouldReceive('readStream')->twice()->andReturnUsing(function ($disk, $key) use ($item) {
                if ($key === $item->reviewed_object_key) {
                    app(MediaObjectService::class)->signed($item, 30);
                }

                return Storage::disk($disk)->readStream($key);
            });
        });
        $this->artisan('media:consolidate-approved --apply')->expectsOutputToContain('eligible=0 bytes=0')->assertSuccessful();
        $this->assertSame($item->object_key, $item->fresh()->object_key);
    }

    public function test_consolidation_does_not_claim_bytes_held_by_another_slot_or_retained_row(): void
    {
        $one = $this->upload('one');
        $two = $this->upload('two');
        $one->thumbnail_key = $one->object_key;
        $one->save();
        // A legacy retained reference on the same disk must count even when soft deleted.
        $other = Media::factory()->create();
        $other->delete();
        DB::table('media')->where('id', $other->id)->update([
            'object_key' => $two->object_key, 'original_object_id' => $two->original_object_id,
        ]);
        $this->artisan('media:consolidate-approved --dry-run')->expectsOutputToContain('eligible=0 bytes=0')->assertSuccessful();
        $this->artisan('media:consolidate-approved --apply')->expectsOutputToContain('eligible=0 bytes=0')->assertSuccessful();
        Storage::disk('photos')->assertExists([$one->object_key, $two->object_key]);
    }

    public function test_consolidated_photo_cannot_be_signed_for_another_upload(): void
    {
        $item = $this->upload('photo');
        $this->artisan('media:consolidate-approved --apply')->assertSuccessful();
        $this->expectException(\LogicException::class);
        app(MediaObjectService::class)->signed($item->refresh(), 30);
    }
}
