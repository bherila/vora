<?php

namespace Tests\Feature\Admin;

use App\Enums\ReportStatus;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Media;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_open_report_counts_toward_the_admin_menu_total(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        Report::factory()->targeting($media)->create([
            'reporter_user_id' => User::factory()->approved()->create()->id,
        ]);

        $this->actingAs($admin)->get('/me')->assertOk()->assertSee('"adminMenu":{"label":"Admin","href":"\/admin","badge":1}', false);
    }

    public function test_non_admin_cannot_list_reports(): void
    {
        // User id 1 is always treated as admin, so burn it on a filler first.
        User::factory()->admin()->create();
        $user = User::factory()->approved()->create();

        $this->actingAs($user)->getJson('/api/admin/reports')->assertForbidden();
    }

    public function test_admin_lists_open_reports_with_item_and_owner(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create(['display_name' => 'Owner One']);
        $reporter = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create(['title' => 'Bad pic']);
        Report::factory()->targeting($media)->create(['reporter_user_id' => $reporter->id]);

        $this->actingAs($admin)->getJson('/api/admin/reports')
            ->assertOk()
            ->assertJsonPath('data.0.reportable.type', 'media')
            ->assertJsonPath('data.0.reportable.label', 'Bad pic')
            ->assertJsonPath('data.0.reportable.owner.id', $owner->id)
            ->assertJsonPath('data.0.status', 'open');
    }

    public function test_admin_lists_user_and_character_reports_with_their_owners(): void
    {
        $admin = User::factory()->admin()->create();
        $reportedUser = User::factory()->approved()->create(['display_name' => 'Reported Profile']);
        $characterOwner = User::factory()->approved()->create(['display_name' => 'Persona Owner']);
        $character = Character::factory()->for($characterOwner)->create(['display_name' => 'Reported Persona']);
        Report::factory()->targeting($reportedUser)->create([
            'reporter_user_id' => User::factory()->approved()->create()->id,
        ]);
        Report::factory()->targeting($character)->create([
            'reporter_user_id' => User::factory()->approved()->create()->id,
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/reports')->assertOk();

        $response
            ->assertJsonFragment([
                'type' => 'user',
                'label' => 'Reported Profile',
            ])
            ->assertJsonFragment([
                'type' => 'character',
                'label' => 'Reported Persona',
            ]);

        $items = collect($response->json('data'))->keyBy('reportable.type');
        $this->assertSame($reportedUser->id, $items['user']['reportable']['owner']['id']);
        $this->assertSame("/users/{$reportedUser->id}", $items['user']['reportable']['href']);
        $this->assertSame($characterOwner->id, $items['character']['reportable']['owner']['id']);
        $this->assertSame("/users/{$characterOwner->id}", $items['character']['reportable']['href']);
    }

    public function test_admin_can_remove_a_reported_character(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $character = Character::factory()->for($owner)->create();
        $report = Report::factory()->targeting($character)->create([
            'reporter_user_id' => User::factory()->approved()->create()->id,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/reports/{$report->id}/act", ['action' => 'delete_item'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.reportable.type', 'character')
            ->assertJsonPath('data.reportable.deleted', true);

        $this->assertSoftDeleted('characters', ['id' => $character->id]);
    }

    public function test_admin_cannot_treat_a_reported_user_as_deletable_content(): void
    {
        $admin = User::factory()->admin()->create();
        $reportedUser = User::factory()->approved()->create();
        $report = Report::factory()->targeting($reportedUser)->create([
            'reporter_user_id' => User::factory()->approved()->create()->id,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/reports/{$report->id}/act", ['action' => 'delete_item'])
            ->assertStatus(422);

        $this->assertNotSoftDeleted('users', ['id' => $reportedUser->id]);
        $this->assertSame(ReportStatus::Open, $report->fresh()->status);
    }

    public function test_admin_can_suspend_a_reported_user_without_deleting_the_account(): void
    {
        $admin = User::factory()->admin()->create();
        $reportedUser = User::factory()->approved()->create();
        $report = Report::factory()->targeting($reportedUser)->create([
            'reporter_user_id' => User::factory()->approved()->create()->id,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/reports/{$report->id}/act", ['action' => 'suspend_owner'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');

        $this->assertNotSoftDeleted('users', ['id' => $reportedUser->id]);
        $this->assertTrue($reportedUser->fresh()->isBanned());
    }

    public function test_dismiss_marks_report_dismissed_without_touching_item(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $reporter = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => $reporter->id]);

        $this->actingAs($admin)->postJson("/api/admin/reports/{$report->id}/act", ['action' => 'dismiss'])
            ->assertOk()
            ->assertJsonPath('data.status', 'dismissed');

        $this->assertNotSoftDeleted('media', ['id' => $media->id]);
        $this->assertFalse($owner->fresh()->isBanned());
    }

    public function test_a_stored_outcome_is_shown_in_the_readers_language_and_the_note_as_written(): void
    {
        $report = Report::factory()->targeting(Media::factory()->create())->create();
        $this->actingAs(User::factory()->admin()->create())->withHeader('Accept-Language', 'es')
            ->postJson("/api/admin/reports/{$report->id}/act", ['action' => 'dismiss', 'notes' => 'Seen before'])
            ->assertOk()
            ->assertJsonPath('data.resolution', 'Descartada, sin medidas — Seen before');

        $this->assertSame('Dismissed — no action taken — Seen before', $report->fresh()->resolution);
    }

    public function test_delete_item_removes_content_and_resolves_sibling_reports(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        $first = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);
        $sibling = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);

        $this->actingAs($admin)->postJson("/api/admin/reports/{$first->id}/act", ['action' => 'delete_item'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');

        $this->assertSoftDeleted('media', ['id' => $media->id]);
        // The other open report against the same item is cleared too.
        $this->assertSame(ReportStatus::Resolved, $sibling->fresh()->status);
    }

    public function test_suspend_owner_bans_account_and_removes_item(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);

        $this->actingAs($admin)->postJson("/api/admin/reports/{$report->id}/act", [
            'action' => 'suspend_owner',
            'notes' => 'Repeated abuse',
        ])->assertOk();

        $owner->refresh();
        $this->assertTrue($owner->isBanned());
        $this->assertTrue((bool) $owner->ban_hides_content);
        $this->assertSoftDeleted('media', ['id' => $media->id]);
    }

    public function test_suspend_owner_keeps_the_note_for_admins_and_shows_only_the_reason_to_the_person(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);

        $this->actingAs($admin)->postJson("/api/admin/reports/{$report->id}/act", [
            'action' => 'suspend_owner',
            'notes' => 'Third report this week; see ticket 42',
            'reason_for_person' => '  Posting other people\'s photos without consent.  ',
        ])->assertOk();

        $owner->refresh();
        $this->assertSame('Posting other people\'s photos without consent.', $owner->ban_reason);
        $this->assertStringContainsString('Third report this week', (string) $report->fresh()->resolution);

        // The person's ban notice shows the reason, never the admin's note.
        $this->actingAs($owner)->get(route('account.banned'))
            ->assertOk()
            ->assertViewHas('initialData', fn (array $data): bool => $data['banned']['reason'] === 'Posting other people\'s photos without consent.')
            ->assertDontSee('Third report this week');
    }

    public function test_suspend_owner_without_a_reason_leaves_the_ban_reason_empty(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);

        $this->actingAs($admin)->postJson("/api/admin/reports/{$report->id}/act", [
            'action' => 'suspend_owner',
            'notes' => 'Internal only',
        ])->assertOk();

        $this->assertNull($owner->fresh()->ban_reason);
    }

    public function test_reason_for_person_is_refused_on_other_actions(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);

        $this->actingAs($admin)->postJson("/api/admin/reports/{$report->id}/act", [
            'action' => 'legal_hold_owner',
            'reason_for_person' => 'Shown to nobody',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason_for_person');

        $this->assertFalse($owner->fresh()->isOnLegalHold());
    }

    public function test_legal_hold_owner_sets_hold_and_removes_item(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);

        $this->actingAs($admin)->postJson("/api/admin/reports/{$report->id}/act", [
            'action' => 'legal_hold_owner',
            'notes' => 'Preserve for counsel',
        ])->assertOk();

        $owner->refresh();
        $this->assertTrue($owner->isOnLegalHold());
        // A legal hold neither suspends the account nor tells the person.
        $this->assertFalse($owner->isBanned());
        $this->assertSame('Preserve for counsel', $owner->legal_hold_note);
        $this->assertNull($owner->ban_reason);
        $this->assertSoftDeleted('media', ['id' => $media->id]);
    }

    public function test_cannot_take_account_action_against_primary_admin(): void
    {
        // MySQL does not rewind AUTO_INCREMENT after test rollbacks.
        $primary = User::factory()->admin()->create(['id' => 1]);
        $admin = User::factory()->admin()->create();
        $media = Media::factory()->for($primary)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => User::factory()->approved()->create()->id]);

        $this->actingAs($admin)->postJson("/api/admin/reports/{$report->id}/act", ['action' => 'suspend_owner'])
            ->assertStatus(422);

        $this->assertFalse($primary->fresh()->isBanned());
    }

    public function test_reports_can_be_narrowed_to_the_account_they_are_about(): void
    {
        $admin = User::factory()->admin()->create();
        [$person, $other, $reporter] = User::factory()->approved()->count(3)->create()->all();
        $media = Media::factory()->for($person)->approved()->create();
        $removed = Media::factory()->for($person)->approved()->create();
        $removed->delete();
        // The admin page already names the account behind a Separate persona.
        $persona = Character::factory()->for($person)->create();
        $message = ChatMessage::factory()->create();
        $message->forceFill(['sender_user_id' => $person->id])->save();
        $mine = collect([$media, $removed, $persona, $person, $message])
            ->map(fn ($item): int => Report::factory()->targeting($item)->create(['reporter_user_id' => $reporter->id])->id);
        // Its author deleted this moment; only the evidence still names them.
        $mine->push(Report::factory()->create([
            'reporter_user_id' => $reporter->id,
            'reportable_type' => 'video_moment',
            'reportable_id' => 999_999,
            'evidence' => ['moment_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'author_user_id' => $person->id],
        ])->id);
        // Same item IDs, another kind of item or another owner.
        Report::factory()->targeting(Media::factory()->for($other)->approved()->create())->create(['reporter_user_id' => $person->id]);
        Report::factory()->targeting($other)->create(['reporter_user_id' => $reporter->id]);

        $response = $this->actingAs($admin)->getJson("/api/admin/reports?status=all&user_id={$person->id}")->assertOk()
            ->assertJsonPath('filtered_user', ['id' => $person->id, 'name' => $person->display_name ?: $person->name])
            ->assertJsonPath('filtered_reporter', null);
        $this->assertEqualsCanonicalizing($mine->all(), array_column($response->json('data'), 'id'));

        // A deleted account's reports stay reachable, and stay named.
        $person->delete();
        $this->getJson("/api/admin/reports?status=all&user_id={$person->id}")->assertOk()
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('filtered_user.id', $person->id);
    }

    public function test_reports_can_be_narrowed_to_the_account_that_filed_them_and_keep_the_filter_while_paging(): void
    {
        config(['media.page_size' => 1]);
        $admin = User::factory()->admin()->create();
        [$reporter, $other] = User::factory()->approved()->count(2)->create()->all();
        Report::factory()->count(2)->create(['reporter_user_id' => $reporter->id]);
        Report::factory()->create(['reporter_user_id' => $other->id]);

        $this->actingAs($admin)->getJson("/api/admin/reports?reporter_id={$reporter->id}&page=2")->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('data.0.reporter.id', $reporter->id)
            ->assertJsonPath('filtered_reporter.id', $reporter->id);
        $this->getJson('/api/admin/reports?user_id=0')->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->getJson('/api/admin/reports?user_id=999999')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('filtered_user', null);
        // An unknown status still lists everything.
        $this->getJson('/api/admin/reports?status=bogus')->assertOk()->assertJsonPath('meta.total', 3);
    }
}
