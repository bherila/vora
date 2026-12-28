<?php

namespace Tests\Feature\Uploads;

use App\Models\Event;
use App\Models\InviteGrant;
use App\Models\Media;
use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\FileStorageService;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use BWH\Auth\Testing\FakeApplicationInvitations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class CodeModeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $other;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_file(base_path('bootstrap/mcp/runner.cjs'))) {
            $this->markTestSkipped('Run pnpm run build:mcp first. The SQLite CI job builds the runtime.');
        }
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->other = User::factory()->admin()->create(['id' => 100]);
        $this->owner = User::factory()->approved()->create();
        $this->token = $this->connect($this->owner);
    }

    private function connect(User $user, bool $admin = false, bool $invitations = false): string
    {
        $html = $this->actingAs($user)->post('/uploads/agent/connect', $admin ? ['admin_photos' => '1'] : ($invitations ? ['invitations' => '1'] : []))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="agent-token"[^>]+value="([^"]+)"/', $html, $matches));

        return $matches[1];
    }

    private function requestCode(string $code, string $name = 'execute'): TestResponse
    {
        return $this->postJson('/api/mcp/code', ['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => ['code' => $code]], 'id' => 1],
            ['Authorization' => 'Bearer '.$this->token]);
    }

    private function program(string $code, string $name = 'execute'): mixed
    {
        $reply = $this->requestCode($code, $name)->assertOk();
        $this->assertFalse($reply->json('result.isError') ?? false, $reply->getContent());

        return json_decode($reply->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['result'];
    }

    private function tool(string $name, array $args = []): array
    {
        return $this->program('() => vora.call("'.$name.'",'.json_encode($args).')');
    }

    public function test_only_two_tools_and_the_bearer_owns_all_nested_reads(): void
    {
        $tools = $this->postJson('/api/mcp/code', ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1],
            ['Authorization' => 'Bearer '.$this->token])->assertOk()->json('result.tools');
        $this->assertSame(['search', 'execute'], array_column($tools, 'name'));
        $this->assertContains('list_uploads', $this->program('() => Object.keys(operations)', 'search'));
        $mine = Media::factory()->for($this->owner)->approved()->create();
        Media::factory()->for($this->other)->approved()->create();
        $this->actingAs($this->other);
        $this->assertSame([$mine->ulid], $this->program('async () => (await vora.call("list_uploads")).files.map(f => f.ulid)'));
        $this->assertSame(['undefined', 'undefined', 'undefined'], $this->program('() => [typeof fetch,typeof process,typeof require]'));
    }

    public function test_overlapping_programs_are_refused_until_the_actor_lock_is_released(): void
    {
        $lock = Cache::lock('mcp-code:'.$this->owner->id, 60);
        $this->assertTrue($lock->get());
        $this->requestCode('() => 1')->assertJsonPath('result.isError', true);
        $lock->release();
        $this->assertSame(1, $this->program('() => 1'));
    }

    public function test_runtime_limits_and_generic_failures(): void
    {
        foreach (['() => {while(true){}}', '() => "x".repeat(70000)', '() => vora.call("unknown")',
            '() => {throw Error("private-marker")}', '() => Array.from({length:13},()=>vora.call("list_uploads"))'] as $code) {
            $this->requestCode($code)->assertOk()->assertJsonPath('result.isError', true)->assertDontSee('private-marker');
        }
        $this->requestCode('() => vora.call("list_uploads")', 'search')->assertJsonPath('result.isError', true);
    }

    private function invitationConnection(User $actor): FakeApplicationInvitations
    {
        $actor->forceFill(['oauth_provider' => config('bherila-auth.oauth_client.provider'), 'oauth_subject' => 'member'.$actor->id])->save();
        $this->token = $this->connect($actor, invitations: true);

        return FakeApplicationInvitations::swap();
    }

    private function invitationPreview(string $action, array $recipients): array
    {
        $proposal = $this->tool('preview_invites', compact('action', 'recipients'));
        $this->assertSame(['action', 'count', 'review_url'], array_keys($proposal));
        $this->assertStringNotContainsString('@', json_encode($proposal));
        $url = $proposal['review_url'];
        $view = $this->get($url)->assertOk();

        return [$url, ['confirmation' => $view->viewData('confirmation')]];
    }

    public function test_invitation_grant_is_separate_and_requires_confirmed_browser_actions(): void
    {
        $names = fn () => $this->program('() => Object.keys(operations)', 'search');
        $this->assertNotContains('invite_history', $names());
        $this->adminConnection();
        $this->assertNotContains('preview_invites', $names());
        $provider = $this->invitationConnection($this->other);
        $this->assertSame(['invite_permissions', 'invite_history', 'preview_invites', 'invite_tree'], $names());
        $this->postJson('/api/mcp/uploads', ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1],
            ['Authorization' => 'Bearer '.$this->token])->assertUnauthorized();
        $this->requestCode('() => vora.call("list_uploads")')->assertJsonPath('result.isError', true);
        $this->assertTrue($this->tool('invite_permissions')['allowed']);
        $this->assertStringNotContainsString('@', json_encode($this->tool('invite_tree')));
        [$url, $body] = $this->invitationPreview('send', ['guest@example.test', 'another@example.test']);
        $provider->assertNothingRequested();
        $this->post($url, [...$body, 'recipients' => ['wrong@example.test']])->assertUnprocessable();
        $this->post($url.'?confirm=1', $body)->assertUnprocessable();
        $this->postJson($url, ['confirmation' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $provider->assertNothingRequested();
        $this->post($url, $body)->assertOk()->assertViewHas('completed', 2);
        $this->post($url, $body)->assertConflict();
        $provider->assertRequestCount(2, 'create');
        $items = $this->tool('invite_history')['items'];
        $this->assertCount(2, $items);
        $this->assertStringNotContainsString('@', json_encode($items));
        $this->assertStringNotContainsString('http', json_encode($items));
        [$url, $body] = $this->invitationPreview('resend', [$items[0]['id']]);
        $this->post($url, $body)->assertOk()->assertViewHas('completed', 1);
        [$url, $body] = $this->invitationPreview('revoke', [$items[0]['id']]);
        $this->post($url, $body)->assertOk()->assertViewHas('completed', 1);
        $provider->assertRequestCount(1, 'resend');
        $provider->assertRequestCount(1, 'revoke');
    }

    public function test_an_agent_cannot_ask_for_an_invitation_that_makes_an_administrator(): void
    {
        $provider = $this->invitationConnection($this->other);
        $this->assertTrue($this->other->isAdmin());
        $this->requestCode('() => vora.call("preview_invites", {action: "send", recipients: ["guest@example.test"], grants_admin: true})')
            ->assertJsonPath('result.isError', true);

        // Nor can it be added when confirming an ordinary batch.
        [$url, $body] = $this->invitationPreview('send', ['guest@example.test']);
        $this->post($url, [...$body, 'grants_admin' => '1'])->assertUnprocessable();
        $provider->assertNotCreated();
        $this->post($url, $body)->assertOk()->assertViewHas('completed', 1);
        $provider->assertCreated('guest@example.test');
        $row = ProviderInvitation::sole();
        $this->assertNull($row->admin_requested_by_user_id);

        // A choice made in the browser after the agent's proposal needs a new review.
        [$url, $body] = $this->invitationPreview('resend', [(string) $row->id]);
        ProviderInvitation::query()->whereKey($row->id)->toBase()->update(['admin_requested_by_user_id' => $this->other->id]);
        $this->post($url, $body)->assertConflict();
        $provider->assertRequestCount(0, 'resend');
    }

    public function test_a_batch_shares_the_individual_invitation_limit_and_reserves_every_action_before_sending(): void
    {
        $provider = $this->invitationConnection($this->other);
        $this->postJson('/api/invitations', ['email' => 'first@example.test'])->assertCreated();
        [$url, $body] = $this->invitationPreview('send', array_map(fn ($i) => "member{$i}@example.test", range(1, 20)));
        $this->post($url, $body)->assertTooManyRequests();
        $provider->assertRequestCount(1, 'create');
    }

    public function test_an_interrupted_batch_stops_and_cannot_be_retried(): void
    {
        $provider = $this->invitationConnection($this->other);
        $provider->respondNext('create', new IssuedInvitation(101, 'pending', now()->addDays(7)->toDateTimeImmutable(), FakeApplicationInvitations::LINK_BASE.'first', true));
        $provider->refuseNext('create', ApplicationInvitationError::Unavailable);
        [$url, $body] = $this->invitationPreview('send', ['first@example.test', 'second@example.test', 'third@example.test']);
        $this->post($url, $body)->assertOk()->assertViewHas('completed', 1)->assertSee('Processing stopped')->assertDontSee(FakeApplicationInvitations::LINK_BASE);
        $this->post($url, $body)->assertConflict();
        $provider->assertRequestCount(2, 'create');
        $this->assertSame('first@example.test', ProviderInvitation::sole()->email);
    }

    public function test_preview_does_not_authorize_a_changed_or_revoked_invitation(): void
    {
        $provider = $this->invitationConnection($this->other);
        [$url, $body] = $this->invitationPreview('send', ['guest@example.test']);
        $this->post($url, $body)->assertOk()->assertViewHas('completed', 1);
        $row = ProviderInvitation::sole();
        [$url, $body] = $this->invitationPreview('revoke', [(string) $row->id]);
        $row->update(['email' => 'changed@example.test']);
        $this->post($url, $body)->assertConflict();
        $provider->assertRequestCount(0, 'revoke');
        [$url, $body] = $this->invitationPreview('send', ['new@example.test']);
        $this->post('/uploads/agent/revoke')->assertOk();
        $this->post($url, $body)->assertConflict();
        $provider->assertRequestCount(1, 'create');
    }

    public function test_member_history_and_balance_are_checked_at_confirmation(): void
    {
        $provider = $this->invitationConnection($this->owner);
        $grant = InviteGrant::create(['user_id' => $this->owner->id, 'quantity' => 1, 'remaining' => 1]);
        $this->assertSame(1, $this->tool('invite_permissions')['remaining']);
        $this->requestCode('() => vora.call("invite_tree")')->assertJsonPath('result.isError', true);
        $this->requestCode('() => vora.call("preview_invites",{action:"send",recipients:["a@example.test","b@example.test"]})')->assertJsonPath('result.isError', true);
        [$url, $body] = $this->invitationPreview('send', ['guest@example.test']);
        $grant->update(['remaining' => 0]);
        $this->post($url, $body)->assertConflict();
        $provider->assertNothingRequested();
        $this->assertSame([], $this->tool('invite_history')['items']);
    }

    public function test_invitation_grant_cannot_follow_a_promotion_or_change_of_browser_session(): void
    {
        $provider = $this->invitationConnection($this->owner);
        InviteGrant::create(['user_id' => $this->owner->id, 'quantity' => 1, 'remaining' => 1]);
        [$url, $body] = $this->invitationPreview('send', ['first@example.test']);
        $this->withSession(['_token' => 'another-session'])->post($url, $body)->assertConflict();
        [$url, $body] = $this->invitationPreview('send', ['second@example.test']);
        $this->owner->forceFill(['is_admin' => true])->save();
        $this->post($url, $body)->assertConflict();
        $this->requestCode('() => vora.call("invite_tree")')->assertUnauthorized();
        $provider->assertNothingRequested();
    }

    private function adminConnection(): void
    {
        $this->token = $this->connect($this->other, true);
    }

    private function eventPhoto(string $filename, string $status = 'approved'): Media
    {
        $event = Event::first() ?? Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);

        return Media::factory()->for($this->owner)->create(['purpose' => 'event', 'event_id' => $event->id,
            'original_filename' => $filename, 'moderation_status' => $status]);
    }

    public function test_cross_owner_search_requires_separate_consent_and_limits_results_to_submitted_event_photos(): void
    {
        $this->actingAs($this->owner)->post('/uploads/agent/connect', ['admin_photos' => '1'])->assertForbidden();
        $this->token = $this->connect($this->other);
        $names = fn () => $this->program('() => Object.keys(operations)', 'search');
        $this->assertNotContains('admin_event_photos', $names());
        $this->adminConnection();
        $this->assertContains('admin_event_photos', $names());
        $one = $this->eventPhoto('Set_100%.jpg');
        $this->eventPhoto('Set-1000.jpg');
        $this->eventPhoto('Set_100%private.jpg')->forceFill(['submitted_at' => null])->save();
        $this->eventPhoto('Set_100%hidden.jpg', 'hidden');

        $result = $this->tool('admin_event_photos', ['prefix' => 'set_100%']);
        $this->assertSame([$one->ulid], array_column($result['photos'], 'file'));
        $this->assertStringNotContainsString($one->object_key, json_encode($result));
        $this->other->forceFill(['is_admin' => false])->save();
        $this->assertNotContains('admin_event_photos', $names());
    }

    public function test_comparison_distinguishes_renamed_bytes_from_visual_matches(): void
    {
        $this->adminConnection();
        foreach (['old-a', 'new-a', 'new-b'] as $file) {
            $this->eventPhoto($file)->forceFill(['version_sha256' => hash('sha256', substr($file, -1)),
                'version_hash' => base64_encode(str_repeat('a', 32))])->saveQuietly();
        }
        $report = $this->tool('compare_event_photos', ['prefix' => 'old-', 'other_prefix' => 'new-']);
        $this->assertSame(1, $report['exact_pairs']);
        $this->assertSame(2, $report['visual_pairs']);
        $this->assertStringNotContainsString(hash('sha256', 'a'), json_encode($report));
    }

    private function pair(): Media
    {
        $photo = $this->eventPhoto('file.jpg');
        $photo->forceFill(['size_bytes' => 5, 'reviewed_object_key' => 'approved/sample.jpg'])->save();
        foreach ([$photo->object_key, $photo->reviewed_object_key] as $key) {
            Storage::disk($photo->disk)->put($key, 'first');
        }

        return $photo;
    }

    public function test_storage_readback_compares_bytes_and_never_returns_storage_keys_or_mutates(): void
    {
        $this->adminConnection();
        $photo = $this->pair();
        $args = ['mode' => 'verify_pair', 'file' => $photo->ulid];
        $this->assertTrue($this->tool('photo_storage', $args)['eligible']);
        $this->assertSame($photo->object_key, $photo->fresh()->object_key);
        Storage::disk($photo->disk)->put($photo->object_key, 'other');
        $this->assertFalse($this->tool('photo_storage', $args)['eligible']);
        $this->assertSame(1, $this->tool('photo_storage', ['mode' => 'summary'])['candidates']);
        $active = $this->tool('photo_storage', ['mode' => 'active']);
        $this->assertSame(1, $active['present']);
        $this->assertStringNotContainsString($photo->reviewed_object_key, json_encode($active));
        Storage::disk($photo->disk)->delete($photo->reviewed_object_key);
        $this->assertSame(1, $this->tool('photo_storage', ['mode' => 'active'])['missing']);
    }

    private function proposal(array $args): array
    {
        $data = $this->tool('preview_event_photos', $args);
        $this->assertArrayNotHasKey('confirmation', $data);
        $view = $this->actingAs($this->other)->get($data['review_url'])->assertOk();

        return [$data['review_url'], ['confirmation' => $view->viewData('confirmation'), 'step' => 0]];
    }

    public function test_only_the_admin_browser_can_confirm_the_frozen_tag_selection_once(): void
    {
        $this->adminConnection();
        $photo = $this->eventPhoto('Set&Sample.jpg');
        $other = $this->eventPhoto('Other.jpg');
        [$url, $body] = $this->proposal(['action' => 'add', 'label' => 'official', 'prefix' => 'set&']);
        $late = $this->eventPhoto('Set&Late.jpg');
        $this->assertDatabaseCount('media_tag_assignments', 0);
        $this->actingAs($this->owner)->postJson($url, $body)->assertForbidden();
        $this->actingAs($this->other)->postJson($url, [...$body, 'files' => [$other->ulid]])->assertUnprocessable();
        $this->postJson($url.'?step=0', $body)->assertUnprocessable();
        $this->postJson($url, ['confirmation' => 'short', 'step' => 60])->assertUnprocessable()->assertJsonValidationErrors(['confirmation', 'step']);
        $this->assertDatabaseCount('media_tag_assignments', 0);
        $this->postJson($url, $body)->assertOk()->assertJsonPath('changed', 1);
        $this->postJson($url, $body)->assertConflict();
        $this->assertTrue($photo->tags()->where('slug', 'official')->exists());
        $this->assertFalse($late->tags()->exists());
        $this->assertDatabaseCount('media_tag_assignments', 1);
        [$remove, $confirm] = $this->proposal(['action' => 'remove', 'label' => 'official', 'prefix' => 'set&']);
        $this->postJson($remove, $confirm)->assertOk()->assertJsonPath('changed', 1);
        $this->assertDatabaseCount('media_tag_assignments', 0);
        $this->assertTrue(AuthAuditLog::where('event', 'agent_photo_applied')->where('acting_user_id', $this->other->id)->exists());
    }

    public function test_changed_revoked_and_expired_proposals_do_nothing(): void
    {
        $this->adminConnection();
        $item = $this->eventPhoto('Photo.jpg');
        $args = ['action' => 'add', 'label' => 'official', 'files' => [$item->ulid]];
        [$url, $body] = $this->proposal($args);
        $item->forceFill(['original_filename' => 'different.jpg'])->save();
        $this->postJson($url, $body)->assertConflict();
        [$url, $body] = $this->proposal($args);
        $this->travel(11)->minutes();
        $this->postJson($url, $body)->assertConflict();
        [$url, $body] = $this->proposal($args);
        $this->post('/uploads/agent/revoke')->assertOk();
        $this->postJson($url, $body)->assertConflict();
        $this->assertDatabaseCount('media_tag_assignments', 0);
    }

    public function test_browser_approval_requires_full_review_and_rechecks_pending_status(): void
    {
        $this->adminConnection();
        $a = $this->eventPhoto('one.jpg', 'pending');
        $b = $this->eventPhoto('two.jpg', 'pending');
        $this->partialMock(FileStorageService::class, function ($mock) {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://media.example.test/preview');
        });
        foreach ([$a, $b] as $m) {
            Storage::disk($m->disk)->put($m->object_key, 'image');
        }
        [$url, $body] = $this->proposal(['action' => 'approve', 'files' => [$a->ulid, $b->ulid]]);
        $this->assertTrue($a->fresh()->isPendingReview());
        $this->postJson($url, $body)->assertOk();
        $this->assertSame('approved', $a->fresh()->moderation_status->value);
        $b->forceFill(['moderation_status' => 'rejected'])->save();
        $this->postJson($url, ['step' => 1, ...['confirmation' => $body['confirmation']]])->assertConflict();
        $this->assertTrue($b->fresh()->isRejected());
    }

    public function test_grouping_a_verified_image_requires_browser_confirmation(): void
    {
        $this->adminConnection();
        $m = $this->pair();
        $m->forceFill(['version_group_ulid' => null, 'version_sha256' => hash('sha256', 'first'), 'mime_type' => 'image/jpeg'])->saveQuietly();
        [$url, $body] = $this->proposal(['action' => 'group', 'files' => [$m->ulid]]);
        $this->assertNull($m->fresh()->version_group_ulid);
        $this->postJson($url, $body)->assertOk();
        $this->assertNotNull($m->fresh()->version_group_ulid);
        Storage::disk('photos')->assertExists($m->object_key);
    }

    public function test_changed_storage_bytes_block_cleanup_even_after_preview(): void
    {
        $this->adminConnection();
        $m = $this->pair();
        [$url, $body] = $this->proposal(['action' => 'consolidate', 'files' => [$m->ulid]]);
        Storage::disk('photos')->put($m->object_key, 'other');
        $this->postJson($url, $body)->assertConflict();
        Storage::disk('photos')->assertExists($m->object_key);
        Storage::disk('photos')->assertExists($m->reviewed_object_key);
    }

    public function test_cleanup_only_releases_matching_bytes_after_confirmation(): void
    {
        $this->adminConnection();
        $m = $this->pair();
        [$url, $body] = $this->proposal(['action' => 'consolidate', 'files' => [$m->ulid]]);
        Storage::disk('photos')->assertExists($m->object_key);
        $this->postJson($url, $body)->assertOk();
        Storage::disk('photos')->assertMissing($m->object_key);
        Storage::disk('photos')->assertExists($m->reviewed_object_key);
        $this->assertSame(1, $this->tool('photo_storage', ['mode' => 'retired'])['missing']);
    }
}
