<?php

namespace Tests\Feature\Moderation;

use App\Enums\AppealReview;
use App\Enums\RestrictionCapability;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Admin\AdminActivityLog;
use App\Services\Admin\AdminWorkQueue;
use App\Services\Moderation\AccountModeration;
use App\Support\RateLimits;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AppealReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // The first account is always an administrator; take it first.
        $this->admin = User::factory()->admin()->create(['name' => 'Reviewer Realname', 'display_name' => 'Reviewer Person']);
    }

    public function test_a_banned_person_learns_the_appeal_was_reviewed_but_not_by_whom_or_the_note(): void
    {
        $person = $this->banned();
        $this->appeal($person, 'Please look again.');
        $this->travel(1)->hours();

        $this->uphold($person, 'Third warning; see the reports.')->assertOk()
            ->assertJsonPath('data.appeal_waiting', false)
            ->assertJsonPath('data.appeal_reviewed_by', 'Reviewer Person')
            ->assertJsonPath('data.appeal_review_note', 'Third warning; see the reports.');

        $person->refresh();
        $this->assertTrue($person->isBanned());
        $this->assertSame('Please look again.', $person->ban_appeal_message);
        $page = $this->actingAs($person)->get('/account/banned')->assertOk()
            ->assertDontSee('Third warning')->assertDontSee('Reviewer');
        $notice = $page->viewData('initialData')['banned'];
        $this->assertSame($person->ban_appeal_reviewed_at->toIso8601String(), $notice['appeal_reviewed_at']);
        $this->assertSame(['reason', 'appeal_message', 'appeal_at', 'appeal_reviewed_at'], array_keys($notice));
        $this->get('/api/account/export')->assertOk()->assertDontSee('Third warning');
        $this->assertArrayNotHasKey('ban_appeal_review_note', $person->toArray());
    }

    public function test_a_restricted_person_learns_the_same(): void
    {
        $person = $this->restricted();
        $this->appeal($person, 'I was only sharing my own photos.');
        $this->uphold($person, 'Not their photos.')->assertOk();

        $page = $this->actingAs($person->refresh())->get('/account/restrictions')->assertOk()
            ->assertDontSee('Not their photos')->assertDontSee('Reviewer');
        $this->assertNotNull($page->viewData('initialData')['restrictionAppeal']['appeal_reviewed_at']);
    }

    public function test_a_new_appeal_after_a_review_waits_again_and_drops_the_old_review(): void
    {
        $person = $this->banned();
        $this->appeal($person, 'First.');
        $this->uphold($person, 'No.')->assertOk();
        $this->assertSame(0, $this->waiting());

        // Even word for word the same.
        $this->appeal($person, 'First.');

        $person->refresh();
        $this->assertSame(1, $this->waiting());
        $this->assertNull($person->ban_appeal_reviewed_at);
        $this->assertNull($person->ban_appeal_reviewed_by_user_id);
        $this->assertNull($person->ban_appeal_review_note);
        $this->uphold($person)->assertOk();
    }

    public function test_an_appeal_changed_while_an_admin_reads_it_stays_open(): void
    {
        $this->freezeSecond();
        $person = $this->banned();
        $this->appeal($person, 'First version.');
        $read = $person->refresh()->appealVersion();
        // In the same second, which the stored time cannot tell apart.
        $this->appeal($person, 'Second version.');

        $this->uphold($person, version: $read)->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.ban_appeal_message', 'Second version.')
            ->assertJsonPath('data.appeal_waiting', true);

        $this->assertNull($person->refresh()->ban_appeal_reviewed_at);
        $this->assertSame(1, $this->waiting());
        $this->assertSame(0, AuthAuditLog::query()->where('event', AdminActivityLog::APPEAL_UPHELD)->count());
        $this->uphold($person)->assertOk();
    }

    public function test_an_appeal_sent_from_a_copy_loaded_before_the_review_still_reopens(): void
    {
        $person = $this->banned();
        $this->appeal($person, 'First.');
        $loadedBeforeTheReview = User::findOrFail($person->id);
        $this->uphold($person, 'No.')->assertOk();

        $this->assertTrue(app(AccountModeration::class)->submitAppeal($loadedBeforeTheReview, 'Second.'));

        $this->assertTrue($person->refresh()->hasAppealWaiting());
        $this->assertNull($person->ban_appeal_review_note);
    }

    public function test_a_review_that_has_nothing_to_close_is_refused(): void
    {
        $person = $this->banned();
        $this->uphold($person, version: str_repeat('a', 64))->assertStatus(409);
        $this->appeal($person, 'Please.');
        $version = $person->refresh()->appealVersion();
        $this->uphold($person, 'First admin.')->assertOk();
        // Another admin with the same page open does not replace the first review.
        $this->uphold($person, 'Second admin.', $version)->assertStatus(409);
        $this->assertSame('First admin.', $person->refresh()->ban_appeal_review_note);

        $lapsed = $this->restricted(['expires_at' => now()->addHour()]);
        $this->appeal($lapsed, 'Please.');
        $this->travel(2)->hours();
        $this->uphold($lapsed)->assertStatus(409);
        $this->assertSame(1, AuthAuditLog::query()->where('event', AdminActivityLog::APPEAL_UPHELD)->count());
    }

    public function test_only_admins_can_review_and_the_input_is_bounded(): void
    {
        $person = $this->banned();
        $this->appeal($person, 'Please.');
        $url = "/api/admin/users/{$person->id}/appeal/uphold";
        $version = $person->refresh()->appealVersion();

        $this->actingAs(User::factory()->approved()->create())->postJson($url, ['appeal_version' => $version])->assertForbidden();
        $this->actingAs($person)->postJson($url, ['appeal_version' => $version])->assertForbidden();
        $this->actingAs($this->admin)->postJson($url)->assertJsonValidationErrorFor('appeal_version');
        $this->postJson($url, ['appeal_version' => [$version]])->assertJsonValidationErrorFor('appeal_version');
        $this->postJson($url, ['appeal_version' => $version, 'note' => str_repeat('x', 5001)])->assertJsonValidationErrorFor('note');
        $this->assertTrue($person->refresh()->hasAppealWaiting());
    }

    public function test_the_review_is_recorded_without_any_text(): void
    {
        $person = $this->banned();
        UserRestriction::factory()->for($person)->capability(RestrictionCapability::MediaView)->create();
        $this->appeal($person, 'Private words.');
        $this->uphold($person, 'Secret note.')->assertOk();

        $row = AuthAuditLog::query()->where('event', AdminActivityLog::APPEAL_UPHELD)->sole();
        $this->assertSame([$person->id, $this->admin->id], [$row->user_id, $row->acting_user_id]);
        $this->assertSame(['suspended' => true, 'capabilities' => ['media.view'], 'note_added' => true], $row->metadata['admin']);
        $this->assertStringNotContainsString('Secret', (string) json_encode(AuthAuditLog::query()->pluck('metadata')));
        $this->assertStringNotContainsString('Private words', (string) json_encode(AuthAuditLog::query()->pluck('metadata')));
    }

    public function test_a_review_that_cannot_be_recorded_is_not_made(): void
    {
        $person = $this->banned();
        $this->appeal($person, 'Please.');
        AuthAuditLog::creating(fn (): bool => false);

        $this->uphold($person)->assertStatus(500);

        $this->assertNull($person->refresh()->ban_appeal_reviewed_at);
    }

    public function test_the_queue_counts_each_waiting_appeal_once_and_matches_its_list(): void
    {
        $banned = $this->banned();
        $restricted = $this->restricted();
        UserRestriction::factory()->for($restricted)->capability(RestrictionCapability::MediaView)->create();
        $both = $this->banned();
        UserRestriction::factory()->for($both)->create();
        foreach ([$banned, $restricted, $both] as $person) {
            $this->appeal($person, 'Please.');
        }
        // Not listed: no appeal, answered, no sanction left, deleted.
        $this->banned();
        $answered = $this->banned();
        $this->appeal($answered, 'Please.');
        $this->uphold($answered)->assertOk();
        User::factory()->approved()->create(['ban_appeal_message' => 'Old.', 'ban_appeal_at' => now()]);
        $deleted = $this->banned();
        $this->appeal($deleted, 'Please.');
        $deleted->delete();
        // Waits for approval as well: that queue has it until then.
        $unapproved = User::factory()->create(['approved_at' => null, 'ban_appeal_message' => 'Please.', 'ban_appeal_at' => now()]);
        UserRestriction::factory()->for($unapproved)->create();

        $counts = app(AdminWorkQueue::class)->counts($this->admin);
        $this->assertSame([1, 3], [$counts['users'], $counts['appeals']]);
        $list = $this->actingAs($this->admin)->getJson('/api/admin/users?status=appeals')->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('counts.appeals', 3);
        $this->assertEqualsCanonicalizing([$banned->id, $restricted->id, $both->id], array_column($list->json('data'), 'id'));
        $this->get('/admin')->assertOk()->assertSee('href="/admin/users?status=appeals"', false);

        $unapproved->forceFill(['approved_at' => now()])->save();
        $counts = app(AdminWorkQueue::class)->counts($this->admin);
        $this->assertSame([0, 4], [$counts['users'], $counts['appeals']]);
    }

    public function test_lifting_the_last_sanction_clears_the_appeal_and_its_review(): void
    {
        $suspended = $this->banned();
        $this->appeal($suspended, 'Please.');
        $this->uphold($suspended, 'No.')->assertOk();
        $this->actingAs($this->admin)->postJson("/api/admin/users/{$suspended->id}/unban")->assertOk();
        $this->assertAppealCleared($suspended);

        $person = $this->restricted();
        $second = UserRestriction::factory()->for($person)->capability(RestrictionCapability::MediaView)->create();
        $this->appeal($person, 'Please.');
        $this->liftRestriction($person, $person->restrictions()->first());
        // One restriction is left, so there is still something to answer.
        $this->assertTrue($person->refresh()->hasAppealWaiting());
        $this->liftRestriction($person, $second);
        $this->assertAppealCleared($person);
    }

    public function test_a_new_sanction_keeps_a_waiting_appeal_and_drops_a_finished_one(): void
    {
        $waiting = $this->restricted();
        $this->appeal($waiting, 'Please.');
        $answered = $this->restricted();
        $this->appeal($answered, 'Please.');
        $this->uphold($answered, 'No.')->assertOk();
        $lapsed = $this->restricted(['expires_at' => now()->addHour()]);
        $this->appeal($lapsed, 'Please.');
        $this->travel(2)->hours();

        $this->actingAs($this->admin);
        foreach ([$waiting, $answered] as $person) {
            $this->postJson("/api/admin/users/{$person->id}/ban")->assertOk();
        }
        $this->postJson("/api/admin/users/{$lapsed->id}/restrictions", ['capability' => 'media.upload'])->assertCreated();

        $this->assertTrue($waiting->refresh()->hasAppealWaiting());
        $this->assertAppealCleared($answered);
        $this->assertAppealCleared($lapsed);

        // Changing the reason of a ban in force is not a new sanction.
        $this->uphold($waiting, 'No.')->assertOk();
        $this->postJson("/api/admin/users/{$waiting->id}/ban", ['reason' => 'Clearer reason'])->assertOk();
        $this->assertSame('No.', $waiting->refresh()->ban_appeal_review_note);
    }

    public function test_a_legal_hold_keeps_the_review_and_a_purge_removes_it_with_the_account(): void
    {
        $person = $this->banned();
        $reviewer = User::factory()->admin()->create();
        $this->appeal($person, 'Please.');
        $this->uphold($person, 'No.', by: $reviewer)->assertOk();
        $this->actingAs($this->admin)->postJson("/api/admin/users/{$person->id}/legal-hold", ['on_hold' => true])->assertOk();
        $this->deleteJson("/api/admin/users/{$person->id}")->assertForbidden();
        $this->assertSame('No.', $person->refresh()->ban_appeal_review_note);

        // The review outlives the admin who made it.
        $this->deleteJson("/api/admin/users/{$reviewer->id}")->assertOk();
        $person->refresh();
        $this->assertNull($person->ban_appeal_reviewed_by_user_id);
        $this->assertNotNull($person->ban_appeal_reviewed_at);
        $this->assertFalse($person->hasAppealWaiting());

        $this->postJson("/api/admin/users/{$person->id}/legal-hold", ['on_hold' => false])->assertOk();
        $this->deleteJson("/api/admin/users/{$person->id}")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $person->id]);
    }

    public function test_appeals_cleared_during_a_legal_hold_are_kept_for_admins_until_it_is_lifted(): void
    {
        $person = $this->banned();
        $reviewer = User::factory()->admin()->create(['display_name' => 'Sam']);
        $this->hold($person);

        // Replaced by the person, then cleared by lifting the ban.
        $this->appeal($person, 'First.');
        $this->uphold($person, 'No.', by: $reviewer)->assertOk();
        $this->appeal($person, 'Second.');
        $this->actingAs($this->admin)->postJson("/api/admin/users/{$person->id}/unban")->assertOk()
            ->assertJsonPath('data.held_appeals.0.message', 'Second.')
            ->assertJsonPath('data.held_appeals.0.reviewed_at', null)
            ->assertJsonPath('data.held_appeals.1.message', 'First.')
            ->assertJsonPath('data.held_appeals.1.reviewed_by', 'Sam')
            ->assertJsonPath('data.held_appeals.1.review_note', 'No.');
        $this->assertAppealCleared($person);
        $this->assertSame(0, $this->waiting());

        // Lifted with the last restriction, and answered before a new sanction.
        $restriction = UserRestriction::factory()->for($person)->create();
        $this->appeal($person, 'Third.');
        $this->liftRestriction($person, $restriction);
        $this->postJson("/api/admin/users/{$person->id}/ban")->assertOk();
        $this->appeal($person, 'Fourth.');
        $this->uphold($person)->assertOk();
        $this->travelTo(now()->addMinute());
        $person->refresh()->forceFill(['banned_at' => null])->save();
        $this->postJson("/api/admin/users/{$person->id}/ban")->assertOk();
        $this->assertSame(['First.', 'Second.', 'Third.', 'Fourth.'], $person->heldAppeals()->orderBy('id')->pluck('message')->all());
        $this->assertAppealCleared($person);

        $list = $this->getJson('/api/admin/users?search='.urlencode($person->email))->assertOk();
        $this->assertCount(4, $list->json('data.0.held_appeals'));

        // The person sees their current state only.
        $this->appeal($person, 'Fifth.');
        $this->actingAs($person);
        foreach (['/api/account/export', '/account/restrictions'] as $url) {
            $body = (string) $this->get($url)->baseResponse->getContent();
            $this->assertStringNotContainsString('Fourth.', $body, $url);
            $this->assertStringNotContainsString('held_appeals', $body, $url);
        }

        // Lifting the hold drops the copies and leaves the current appeal.
        $this->actingAs($this->admin)->postJson("/api/admin/users/{$person->id}/legal-hold", ['on_hold' => false])->assertOk()
            ->assertJsonPath('data.held_appeals', [])
            ->assertJsonPath('data.ban_appeal_message', 'Fifth.');
        $this->assertDatabaseCount('held_appeals', 0);
        $this->appeal($person, 'Sixth.');
        $this->assertDatabaseCount('held_appeals', 0);
    }

    public function test_sending_appeals_is_limited_per_person(): void
    {
        $person = $this->banned();
        foreach (range(1, RateLimits::APPEALS_PER_HOUR) as $attempt) {
            $this->appeal($person, "Attempt {$attempt}");
        }
        $this->actingAs($person)->postJson('/api/account/appeal', ['message' => 'Again'])->assertTooManyRequests();
        $this->appeal($this->banned(), 'Someone else.');
    }

    public function test_the_service_refuses_without_a_sanction(): void
    {
        $person = User::factory()->approved()->create();
        $moderation = app(AccountModeration::class);

        $this->assertFalse($moderation->submitAppeal($person, 'Hello.'));
        $this->assertSame(AppealReview::NotWaiting, $moderation->upholdAppeal($person, $this->admin, str_repeat('a', 64), null));
    }

    private function banned(): User
    {
        return User::factory()->approved()->banned()->create();
    }

    /** @param array<string, mixed> $attributes */
    private function restricted(array $attributes = []): User
    {
        $person = User::factory()->approved()->create();
        UserRestriction::factory()->for($person)->create($attributes);

        return $person;
    }

    private function appeal(User $person, string $message): void
    {
        $this->actingAs($person)->postJson('/api/account/appeal', ['message' => $message])->assertOk();
    }

    private function uphold(User $person, ?string $note = null, ?string $version = null, ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->admin)->postJson("/api/admin/users/{$person->id}/appeal/uphold", [
            'appeal_version' => $version ?? User::findOrFail($person->id)->appealVersion(),
            'note' => $note,
        ]);
    }

    private function hold(User $person): void
    {
        $this->actingAs($this->admin)->postJson("/api/admin/users/{$person->id}/legal-hold", ['on_hold' => true])->assertOk();
    }

    private function liftRestriction(User $person, ?UserRestriction $restriction): void
    {
        $this->actingAs($this->admin)->deleteJson("/api/admin/users/{$person->id}/restrictions/{$restriction?->id}")->assertOk();
    }

    private function waiting(): int
    {
        return app(AdminWorkQueue::class)->counts($this->admin)['appeals'];
    }

    private function assertAppealCleared(User $person): void
    {
        $person->refresh();
        foreach (['ban_appeal_message', 'ban_appeal_at', 'ban_appeal_reviewed_at', 'ban_appeal_reviewed_by_user_id', 'ban_appeal_review_note'] as $column) {
            $this->assertNull($person->getAttribute($column), $column);
        }
    }
}
