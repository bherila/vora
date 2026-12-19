<?php

namespace Tests\Feature\Uploads;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\RestrictionCapability;
use App\Models\Event;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\PrivacyAuditLog;
use App\Models\User;
use App\Models\UserRestriction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class UploadAgentTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/mcp/uploads';

    private User $owner;

    private User $other;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->other = User::factory()->admin()->create(['id' => 100]);
        $this->owner = User::factory()->approved()->create(['library_enabled' => true]);
        $this->token = $this->connect($this->owner);
    }

    private function connect(User $user): string
    {
        $html = $this->actingAs($user)->post('/uploads/agent/connect')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="agent-token"[^>]+value="([^"]+)"/', $html, $matches));

        return $matches[1];
    }

    public function test_owner_audit_counts_only_my_versions_even_if_another_uploader_is_the_cover(): void
    {
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $key = (string) Str::ulid();
        $photos = [];
        foreach ([$this->owner, $this->owner, $this->other] as $user) {
            $photo = Media::factory()->for($user)->approved()->create(['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);
            $photo->forceFill(['curated_group_ulid' => $key, 'version_cover' => $user->is($this->other)])->saveQuietly();
            $photos[] = $photo;
        }
        $rows = collect($this->tool('list_uploads')['files'])->keyBy('ulid');
        $this->assertCount(2, $rows);
        $this->assertSame(2, $rows[$photos[0]->ulid]['photo_versions']['visible_count']);
        $this->assertSame($photos[0]->ulid, $rows[$photos[1]->ulid]['photo_group_ulid']);
        $this->assertStringNotContainsString($key, $rows->toJson());
        $this->assertStringNotContainsString($photos[2]->ulid, $rows->toJson());
    }

    public function test_only_an_admin_can_propose_tagging_and_the_browser_must_review_while_connected(): void
    {
        $event = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        Media::factory()->for($this->owner)->approved()->create(['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);
        $args = ['event_ulid' => $event->ulid, 'attendee_id' => $this->owner->id, 'label' => 'official', 'action' => 'add'];
        $this->token = $this->connect($this->other);
        $proposal = $this->tool('propose_media_tag', $args);
        $this->assertEqualsCanonicalizing(['review_url', 'expires_at'], array_keys($proposal));
        parse_str(parse_url($proposal['review_url'], PHP_URL_FRAGMENT), $fragment);
        $request = [...$args, 'attendee_id' => (string) $this->owner->id, 'scope' => 'matching', 'proposal' => $fragment['proposal']];
        $url = '/api/admin/events/media/tags';
        $this->actingAs($this->other)->postJson($url, [...$request, 'action' => 'remove'])->assertConflict();
        $confirmation = $this->postJson($url, $request)->assertOk()->assertJsonPath('data.changed', 1)->json('data.confirmation');
        $this->post('/uploads/agent/revoke')->assertOk();
        $this->postJson($url, [...$request, 'confirmation' => $confirmation])->assertConflict();
        $this->assertDatabaseCount('media_tag_assignments', 0);
    }

    private function draft(?User $user = null): Media
    {
        return Media::factory()->for($user ?? $this->owner)->approved()->unsubmitted()->create([
            'upload_batch' => (string) Str::uuid(), 'file_hash' => bin2hex(random_bytes(32)),
            'original_filename' => 'photo.jpg', 'source_path' => 'Trip/Day 1/photo.jpg', 'reported_captured_at' => '2019-03-04T05:06:07',
        ]);
    }

    /** @param array<string, mixed> $params */
    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1],
            ['Authorization' => 'Bearer '.$this->token]);
    }

    /** @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments = []): array
    {
        $response = $this->rpc('tools/call', compact('name', 'arguments'))->assertOk();
        $this->assertFalse($response->json('result.isError') ?? false, $response->getContent());

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<Media>  $files
     * @param  array<string, mixed>  $options
     * @return array{string, string}
     */
    private function preview(array $files, array $options = ['kind' => 'profile', 'audience' => 'followers']): array
    {
        $result = $this->tool('preview_uploads', ['files' => array_map(fn (Media $m) => $m->ulid, $files), ...$options]);
        $this->assertArrayNotHasKey('confirmation', $result);
        $url = $result['review_url'];
        $page = $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('From')->assertSee('To');
        foreach ($files as $file) {
            $page->assertSee($file->ulid);
        }

        return [$url, $page->viewData('confirmation')];
    }

    public function test_renewable_connections_are_opt_in(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource'.self::ENDPOINT)->assertNotFound();
        $this->actingAs($this->owner)->get('/uploads/agent')->assertOk()
            ->assertDontSee('Manage connected agents')->assertSee('Revoke manual access');
    }

    public function test_mcp_negotiation_tool_list_and_batch_cap(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()->assertJsonPath('result.serverInfo.name', 'Vora upload organizer');
        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');
        $this->assertEqualsCanonicalizing(['list_uploads', 'list_destinations', 'preview_uploads'], array_column($tools, 'name'));
        foreach ([1, 2, 100] as $size) {
            $this->postJson(self::ENDPOINT, array_fill(0, $size, ['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1]),
                ['Authorization' => 'Bearer '.$this->token])->assertBadRequest()->assertJsonPath('error.code', -32600);
        }
    }

    public function test_metadata_is_owner_only_even_for_an_admin_and_browser_auth_is_not_enough(): void
    {
        $file = $this->draft();
        $this->draft($this->other);
        $this->postJson(self::ENDPOINT, ['method' => 'ping'])->assertUnauthorized();
        $this->actingAs($this->other);
        $rows = $this->tool('list_uploads')['files'];
        $this->assertCount(1, $rows);
        $this->assertSame($file->ulid, $rows[0]['ulid']);
        $this->assertSame('Trip/Day 1/photo.jpg', $rows[0]['source_path']);
        $this->assertSame('2019-03-04T05:06:07', $rows[0]['captured_at']);
        $this->assertSame('not_submitted', $rows[0]['destination']);
        $this->assertArrayNotHasKey('url', $rows[0]);
        $this->token = $this->connect($this->other);
        $this->assertNotSame($file->ulid, $this->tool('list_uploads')['files'][0]['ulid']);
        $this->rpc('tools/call', ['name' => 'preview_uploads', 'arguments' => ['kind' => 'profile', 'audience' => 'everyone', 'files' => [$file->ulid]]])
            ->assertJsonPath('result.isError', true);
    }

    public function test_only_the_owner_can_confirm_the_exact_preview_once(): void
    {
        $file = $this->draft();
        $second = $this->draft();
        [$url, $confirmation] = $this->preview([$file]);
        [$otherUrl, $otherConfirmation] = $this->preview([$second]);
        $this->assertFalse($file->fresh()->isSubmitted());
        $this->actingAs($this->other)->get($url)->assertConflict()->assertDontSee($file->ulid);
        $this->post($url, compact('confirmation'))->assertConflict();
        $this->actingAs($this->owner)->post($url, ['confirmation' => $otherConfirmation])->assertForbidden();
        $this->post($url, ['files' => [$second->ulid], 'confirmation' => $confirmation])->assertUnprocessable();
        $this->assertFalse($file->fresh()->isSubmitted());
        $this->post($url, compact('confirmation'))->assertStatus(303)->assertRedirect('/uploads/agent');
        $this->assertSame(Audience::Followers, $file->fresh()->audience);
        $this->assertFalse($second->fresh()->isSubmitted());
        $this->get('/uploads/agent')->assertOk()->assertSee('Your confirmed changes have been applied');
        $this->post($url, compact('confirmation'))->assertConflict()->assertSee('already applied');
        $this->get($url)->assertConflict()->assertSee('already applied');
        $this->actingAs($this->other)->get($url)->assertConflict()->assertDontSee('already applied');
        $this->actingAs($this->owner);
        $this->post($otherUrl, compact('confirmation'))->assertForbidden();
    }

    public function test_shared_collection_membership_is_bound_even_when_count_stays_the_same(): void
    {
        $file = $this->draft();
        $group = $this->owner->libraryCollections()->create(['name' => 'Family']);
        $group->members()->attach($this->other);
        $this->assertTrue($this->tool('list_destinations')['collections'][0]['shared']);
        [$url, $confirmation] = $this->preview([$file], ['kind' => 'collection', 'target' => $group->ulid]);
        $this->get($url)->assertSee('members can view and save');
        $group->members()->sync([User::factory()->approved()->create()->id]);
        $this->post($url, compact('confirmation'))->assertConflict();
        $this->assertFalse($file->fresh()->isSubmitted());
        [$url, $confirmation] = $this->preview([$file], ['kind' => 'collection', 'target' => $group->ulid]);
        $this->post($url, compact('confirmation'))->assertStatus(303)->assertRedirect('/uploads/agent');
        $this->assertTrue($group->items()->where('media_id', $file->id)->exists());
    }

    public function test_lost_event_access_refuses_then_fresh_review_uses_event_submit(): void
    {
        $file = $this->draft();
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles']);
        $event->members()->attach($this->owner);
        $options = ['kind' => 'event', 'target' => $event->ulid];
        [$url, $confirmation] = $this->preview([$file], $options);
        $event->members()->detach($this->owner);
        $this->post($url, compact('confirmation'))->assertConflict();
        $this->assertFalse($file->fresh()->isSubmitted());
        $event->members()->attach($this->owner);
        [$url, $confirmation] = $this->preview([$file], $options);
        $this->post($url, compact('confirmation'))->assertStatus(303)->assertRedirect('/uploads/agent');
        $this->assertSame(MediaPurpose::Event, $file->fresh()->purpose);
        $this->assertSame('2019-03-04 13:06:07', $file->fresh()->captured_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_changes_to_a_file_or_its_privacy_invalidate_the_entire_group(): void
    {
        $file = $this->draft();
        $second = $this->draft();
        foreach (['title' => 'Changed', 'audience' => Audience::Everyone, 'source_path' => 'Other/photo.jpg'] as $field => $value) {
            [$url, $confirmation] = $this->preview([$file, $second]);
            $second->forceFill([$field => $value])->save();
            $this->post($url, compact('confirmation'))->assertConflict();
            $this->assertFalse($file->fresh()->isSubmitted());
        }
    }

    public function test_a_bearer_can_read_without_a_browser_but_cannot_approve_or_create_another_connection(): void
    {
        $file = $this->draft();
        [$url, $confirmation] = $this->preview([$file]);
        auth()->forgetGuards();
        $this->flushSession();
        $this->assertSame($file->ulid, $this->tool('list_uploads')['files'][0]['ulid']);
        $headers = ['Authorization' => 'Bearer '.$this->token];
        $this->postJson($url, compact('confirmation'), $headers)->assertUnauthorized();
        $this->postJson('/uploads/agent/connect', [], $headers)->assertUnauthorized();
        $this->assertFalse($file->fresh()->isSubmitted());
        $this->owner->forceFill(['is_disabled' => true])->saveQuietly();
        $this->rpc('tools/list')->assertUnauthorized();
    }

    public function test_existing_profile_edits_use_the_web_privacy_audit_and_recheck_recipients(): void
    {
        $file = Media::factory()->for($this->owner)->approved()->create(['audience' => Audience::Everyone]);
        [$url, $confirmation] = $this->preview([$file]);
        FollowRequest::create(['requester_id' => $this->other->id, 'recipient_id' => $this->owner->id, 'status' => 'accepted']);
        $this->post($url, compact('confirmation'))->assertConflict();
        $this->assertSame(Audience::Everyone, $file->fresh()->audience);
        [$url, $confirmation] = $this->preview([$file]);
        $this->post($url, compact('confirmation'))->assertStatus(303)->assertRedirect('/uploads/agent');
        $this->assertSame(Audience::Followers, $file->fresh()->audience);
        $this->assertDatabaseHas('privacy_audit_logs', ['privacyable_id' => $file->id, 'action' => PrivacyAuditLog::ACTION_UPDATED, 'user_id' => $this->owner->id]);
    }

    public function test_a_new_restriction_stops_an_existing_proposal(): void
    {
        $file = $this->draft();
        [$url, $confirmation] = $this->preview([$file]);
        UserRestriction::create(['user_id' => $this->owner->id, 'capability' => RestrictionCapability::MediaUpload]);
        $this->post($url, compact('confirmation'))->assertConflict();
        $this->assertFalse($file->fresh()->isSubmitted());
    }

    public function test_oversized_or_ambiguous_proposals_are_refused(): void
    {
        $file = $this->draft();
        $profile = ['kind' => 'profile', 'files' => [$file->ulid]];
        foreach ([
            $profile, $profile + ['audience' => 'only_me', 'discoverable' => true],
            $profile + ['audience' => 'everyone', 'confirm' => true],
            ['kind' => 'collection', 'files' => array_fill(0, 26, $file->ulid)],
            ['kind' => 'collection', 'files' => [$file->ulid, $file->ulid]],
        ] as $arguments) {
            $this->rpc('tools/call', ['name' => 'preview_uploads', 'arguments' => $arguments])->assertJsonPath('result.isError', true);
        }
        $this->assertFalse($file->fresh()->isSubmitted());
    }

    public function test_lists_only_visible_events_and_the_owners_current_library_filing(): void
    {
        $file = $this->draft();
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $event->members()->attach($this->owner);
        $eventFile = Media::factory()->for($this->owner)->approved()->create(['event_id' => $event->id, 'purpose' => MediaPurpose::Event]);
        $group = $this->owner->libraryCollections()->create(['name' => 'Album']);
        $group->members()->attach($this->other);
        [$url, $confirmation] = $this->preview([$file], ['kind' => 'collection', 'target' => $group->ulid]);
        $this->post($url, compact('confirmation'))->assertStatus(303)->assertRedirect('/uploads/agent');
        $rows = collect($this->tool('list_uploads')['files'])->keyBy('ulid');
        $this->assertSame($group->ulid, $rows[$file->ulid]['collections'][0]['ulid']);
        $this->assertTrue($rows[$file->ulid]['collections'][0]['shared']);
        $this->assertSame('Reception', $rows[$eventFile->ulid]['event']['name']);
        $event->members()->detach($this->owner);
        $this->assertSame([], $this->tool('list_destinations')['events']);
        $this->assertNull(collect($this->tool('list_uploads')['files'])->keyBy('ulid')[$eventFile->ulid]['event']);
    }

    public function test_revocation_and_expiry_end_access_and_invalidate_reviews(): void
    {
        [$url, $confirmation] = $this->preview([$this->draft()]);
        $this->post('/uploads/agent/revoke')->assertOk();
        $this->rpc('tools/list')->assertUnauthorized();
        $this->token = $this->connect($this->owner);
        $this->post($url, compact('confirmation'))->assertConflict();
        [$url, $confirmation] = $this->preview([$this->draft()]);
        $this->travel(11)->minutes();
        $this->post($url, compact('confirmation'))->assertConflict();
        $this->travel(20)->minutes();
        $this->rpc('tools/list')->assertUnauthorized();
    }
}
