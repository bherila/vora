<?php

namespace Tests\Feature\Admin;

use App\Models\Event;
use App\Models\InviteGrant;
use App\Models\Media;
use App\Models\Report;
use App\Models\StaticPage;
use App\Models\User;
use App\Services\Admin\AdminActivityLog;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // The first account is always an administrator; take it first.
        $this->admin = User::factory()->admin()->create();
    }

    /** @return array<string, mixed> */
    private function only(string $event): array
    {
        $row = AuthAuditLog::query()->where('event', $event)->sole();
        $this->assertSame($this->admin->id, $row->acting_user_id);
        $this->assertSame('admin', $row->auth_method);

        return ['user_id' => $row->user_id, 'email' => $row->email, 'details' => $row->metadata['admin'] ?? null];
    }

    public function test_a_ban_and_its_lifting_are_recorded_without_the_reason_text(): void
    {
        $person = User::factory()->approved()->create();

        $this->actingAs($this->admin)->postJson("/api/admin/users/{$person->id}/ban", [
            'reason' => 'Spamming the feed',
            'hide_content' => true,
        ])->assertOk();
        $this->postJson("/api/admin/users/{$person->id}/unban")->assertOk();
        // Lifting a ban that is not there records nothing.
        $this->postJson("/api/admin/users/{$person->id}/unban")->assertOk();

        $ban = $this->only(AdminActivityLog::ACCOUNT_BANNED);
        $this->assertSame($person->id, $ban['user_id']);
        $this->assertSame(['hides_content' => true, 'reason_shown' => true], $ban['details']);
        $this->assertSame($person->id, $this->only(AdminActivityLog::ACCOUNT_UNBANNED)['user_id']);
        $this->assertStringNotContainsString('Spamming', (string) json_encode(AuthAuditLog::query()->pluck('metadata')));
    }

    public function test_legal_holds_are_recorded_without_the_note(): void
    {
        $person = User::factory()->approved()->create();

        $this->actingAs($this->admin)->postJson("/api/admin/users/{$person->id}/legal-hold", ['on_hold' => true, 'note' => 'Counsel request 7'])->assertOk();
        $this->postJson("/api/admin/users/{$person->id}/legal-hold", ['on_hold' => false])->assertOk();
        $this->postJson("/api/admin/users/{$person->id}/legal-hold", ['on_hold' => false])->assertOk();

        $this->assertSame(['already_on_hold' => false], $this->only(AdminActivityLog::LEGAL_HOLD_PLACED)['details']);
        $this->assertSame($person->id, $this->only(AdminActivityLog::LEGAL_HOLD_RELEASED)['user_id']);
        $this->assertStringNotContainsString('Counsel', (string) json_encode(AuthAuditLog::query()->pluck('metadata')));
    }

    public function test_account_setting_changes_record_before_and_after_but_not_a_birth_date(): void
    {
        $person = User::factory()->approved()->create(['storage_limit_bytes' => null, 'birth_date' => '1990-01-02']);

        $this->actingAs($this->admin)->patchJson("/api/admin/users/{$person->id}", [
            'storage_limit_bytes' => 1024,
            'library_enabled' => ! $person->library_enabled,
            'birth_date' => '1991-03-04',
        ])->assertOk();

        $changes = $this->only(AdminActivityLog::ACCOUNT_UPDATED)['details']['changes'];
        $this->assertSame(['from' => null, 'to' => 1024], $changes['storage_limit_bytes']);
        $this->assertSame(['from' => (bool) $person->library_enabled, 'to' => ! $person->library_enabled], $changes['library_enabled']);
        $this->assertSame('changed', $changes['birth_date']);
        $encoded = (string) json_encode(AuthAuditLog::query()->pluck('metadata'));
        $this->assertStringNotContainsString('1991', $encoded);
        $this->assertStringNotContainsString('1990', $encoded);
    }

    public function test_an_update_that_changes_nothing_records_nothing(): void
    {
        $person = User::factory()->approved()->create(['library_enabled' => true]);

        $this->actingAs($this->admin)->patchJson("/api/admin/users/{$person->id}", ['library_enabled' => true])->assertOk();

        $this->assertDatabaseMissing('auth_audit_log', ['event' => AdminActivityLog::ACCOUNT_UPDATED]);
    }

    public function test_restrictions_are_recorded(): void
    {
        $person = User::factory()->approved()->create();

        $id = $this->actingAs($this->admin)->postJson("/api/admin/users/{$person->id}/restrictions", [
            'capability' => 'comment.create',
            'reason' => 'Cooling off',
        ])->assertCreated()->json('data.id');
        $this->deleteJson("/api/admin/users/{$person->id}/restrictions/{$id}")->assertOk();

        $this->assertSame(['capability' => 'comment.create', 'expires_at' => null], $this->only(AdminActivityLog::RESTRICTION_ADDED)['details']);
        $this->assertSame(['capability' => 'comment.create'], $this->only(AdminActivityLog::RESTRICTION_LIFTED)['details']);
    }

    public function test_a_permanent_deletion_keeps_only_the_account_number(): void
    {
        $person = User::factory()->approved()->create(['email' => 'gone@example.com']);

        $this->actingAs($this->admin)->deleteJson("/api/admin/users/{$person->id}")->assertOk();

        $purge = $this->only(AdminActivityLog::ACCOUNT_PURGED);
        $this->assertNull($purge['user_id']);
        $this->assertNull($purge['email']);
        $this->assertSame(['purged_user_id' => $person->id, 'sign_in_refused' => true], $purge['details']);
    }

    public function test_a_report_action_is_recorded_under_the_account(): void
    {
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);

        $this->actingAs($this->admin)->postJson("/api/admin/reports/{$report->id}/act", [
            'action' => 'suspend_owner',
            'notes' => 'Internal only',
            'reason_for_person' => 'Posting others\' photos',
        ])->assertOk();

        $acted = $this->only(AdminActivityLog::REPORT_ACTED);
        $this->assertSame($owner->id, $acted['user_id']);
        $this->assertSame(['report_id' => $report->id, 'action' => 'suspend_owner', 'item_type' => 'media', 'reason_shown' => true], $acted['details']);
        $this->assertStringNotContainsString('Internal only', (string) json_encode(AuthAuditLog::query()->pluck('metadata')));
    }

    public function test_site_wide_changes_are_recorded(): void
    {
        $page = StaticPage::query()->create(['slug' => 'about-us', 'title' => 'About', 'body_markdown' => 'Hi', 'is_published' => true, 'show_in_footer' => false, 'sort_order' => 0]);

        $this->actingAs($this->admin)->putJson("/api/admin/pages/{$page->id}", [
            'slug' => 'about-us', 'title' => 'About us', 'body_markdown' => 'Hi', 'is_published' => true, 'show_in_footer' => false, 'sort_order' => 0,
        ])->assertOk();
        $this->putJson('/api/admin/app-icon/short-name', ['short_name' => 'Vora'])->assertOk();
        $this->putJson('/api/admin/storage-settings', ['default_storage_limit_bytes' => 2048])->assertOk();

        $page = $this->only(AdminActivityLog::STATIC_PAGE_SAVED)['details'];
        $this->assertSame(['about-us', false], [$page['slug'], $page['created']]);
        $this->assertContains('title', $page['fields']);
        $this->assertNotContains('body_markdown', $page['fields']);
        $this->assertSame(['change' => 'short_name'], $this->only(AdminActivityLog::APP_ICON_CHANGED)['details']);
        $this->assertSame(2048, $this->only(AdminActivityLog::STORAGE_DEFAULT_CHANGED)['details']['to']);
    }

    public function test_issuing_invites_to_everyone_is_recorded_once_without_naming_anyone(): void
    {
        User::factory()->approved()->count(2)->create();

        $this->actingAs($this->admin)->postJson('/api/admin/invites/issue', ['quantity' => 2, 'expires_in_days' => 30])->assertOk();

        $issued = $this->only(AdminActivityLog::INVITES_ISSUED_TO_ALL);
        $this->assertNull($issued['user_id']);
        $this->assertNull($issued['email']);
        $this->assertSame(['quantity' => 2, 'expires_in_days' => 30, 'recipients' => 3, 'at_provider' => false], $issued['details']);
    }

    public function test_adding_default_pages_records_the_pages_created_and_a_repeat_records_nothing(): void
    {
        StaticPage::query()->create(['slug' => 'privacy', 'title' => 'Privacy', 'body_markdown' => 'Ours', 'is_published' => true, 'show_in_footer' => false, 'sort_order' => 0]);

        $this->actingAs($this->admin)->postJson('/api/admin/pages/seed-defaults')->assertOk();
        $this->postJson('/api/admin/pages/seed-defaults')->assertOk()->assertJsonPath('data.created', []);

        $added = $this->only(AdminActivityLog::DEFAULT_PAGES_ADDED);
        $this->assertNull($added['user_id']);
        $this->assertSame(['slugs' => ['home', 'terms']], $added['details']);
    }

    public function test_invites_for_everyone_that_cannot_be_recorded_are_not_given(): void
    {
        User::factory()->approved()->create();
        AuthAuditLog::creating(static fn (): bool => false);
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->admin)->postJson('/api/admin/invites/issue', ['quantity' => 1]);
            $this->fail('Unrecorded invites must not commit.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('Admin activity was not recorded.', $failure->getMessage());
        } finally {
            AuthAuditLog::flushEventListeners();
        }

        $this->assertSame(0, InviteGrant::query()->count());
    }

    public function test_event_access_changes_name_the_events(): void
    {
        config(['instance.modules.events' => true]);
        $person = User::factory()->approved()->create();
        $shower = Event::create(['name' => 'Shower', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $rehearsal = Event::create(['name' => 'Rehearsal', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $shower->members()->attach($person->id);

        $this->actingAs($this->admin)->putJson("/api/admin/events/attendees/{$person->id}/access", ['event_ulids' => [$rehearsal->ulid]])->assertOk();
        // Saving the same access again is not a change.
        $this->putJson("/api/admin/events/attendees/{$person->id}/access", ['event_ulids' => [$rehearsal->ulid]])->assertOk();

        $access = $this->only(AdminActivityLog::EVENT_ACCESS_CHANGED);
        $this->assertSame($person->id, $access['user_id']);
        $this->assertSame(['added' => [$rehearsal->ulid], 'removed' => [$shower->ulid]], $access['details']);
    }

    public function test_a_change_that_cannot_be_recorded_is_not_made(): void
    {
        $person = User::factory()->approved()->create();
        AuthAuditLog::creating(static fn (): bool => false);
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->admin)->postJson("/api/admin/users/{$person->id}/ban", ['hide_content' => false]);
            $this->fail('An unrecorded ban must not commit.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('Admin activity was not recorded.', $failure->getMessage());
        } finally {
            AuthAuditLog::flushEventListeners();
        }

        $this->assertFalse($person->fresh()->isBanned());
    }
}
