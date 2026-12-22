<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\FollowRequest;
use App\Models\InviteGrant;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NavbarHydrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_navbar_items_are_hydrated_from_blade(): void
    {
        $payload = $this->initialData($this->get('/')->assertOk()->getContent());

        $navbar = $payload['navbar'];

        $this->assertFalse($navbar['authenticated']);
        $this->assertSame(config('app.name'), $navbar['brand']['label']);
        $this->assertSame('/', $navbar['brand']['href']);
        $this->assertSame(['Home'], array_column($navbar['navItems'], 'label'));
        $this->assertSame(['Log in'], array_column($navbar['guestMenuItems'], 'label'));
        $this->assertNull($navbar['adminMenu']);
        $this->assertNull($navbar['accountMenu']);
    }

    public function test_authenticated_navbar_items_are_hydrated_from_blade(): void
    {
        $user = User::factory()->approved()->create(['display_name' => 'Nova Vega']);
        // Invites appear for whoever can invite: here, from a balance an administrator issued.
        InviteGrant::factory()->create(['user_id' => $user->id, 'quantity' => 2, 'remaining' => 2]);

        $payload = $this->initialData($this->actingAs($user)->get('/me')->assertOk()->getContent());

        $navbar = $payload['navbar'];

        $this->assertTrue($navbar['authenticated']);
        // A new account has no one to message and no requests waiting.
        $this->assertSame([
            'Feed',
            'Profile',
            'Explore',
            'People',
        ], array_column($navbar['navItems'], 'label'));
        $this->assertSame('/feed', $navbar['navItems'][0]['href']);
        $this->assertSame('/me', $navbar['navItems'][1]['href']);
        // Persona-free users retain the direct avatar/profile link.
        $this->assertSame('Nova Vega', $navbar['accountMenu']['label']);
        $this->assertNull($navbar['accountMenu']['avatarUrl']);
        $this->assertSame('/me', $navbar['accountMenu']['profileHref']);
        $this->assertSame(['Your activity', 'Your media', 'Library', 'Hidden items', 'Settings', 'Invites', 'Log out'], array_column($navbar['accountMenu']['items'], 'label'));
        $this->assertSame('/me/activity', $navbar['accountMenu']['items'][0]['href']);
        $this->assertSame('/me/media', $navbar['accountMenu']['items'][1]['href']);
        $this->assertSame('/library', $navbar['accountMenu']['items'][2]['href']);
        $this->assertSame('/me/hidden', $navbar['accountMenu']['items'][3]['href']);
        $this->assertSame('/invitations', $navbar['accountMenu']['items'][5]['href']);
        $this->assertSame([], $navbar['guestMenuItems']);
    }

    public function test_messages_appears_once_there_is_a_mutual_follow_and_requests_while_one_waits(): void
    {
        User::factory()->admin()->create();
        $user = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $items = fn (): array => array_column($this->initialData($this->actingAs($user)->get('/me')->assertOk()->getContent())['navbar']['navItems'], 'badge', 'label');

        $this->assertArrayNotHasKey('Messages', $items());
        $this->assertArrayNotHasKey('Requests', $items());

        FollowRequest::query()->create(['requester_id' => $other->id, 'recipient_id' => $user->id, 'status' => FollowRequest::STATUS_PENDING]);
        $this->assertSame(1, $items()['Requests']);

        FollowRequest::query()->where('requester_id', $other->id)->update(['status' => FollowRequest::STATUS_ACCEPTED, 'responded_at' => now()]);
        // One-way: no one to message yet.
        $this->assertArrayNotHasKey('Messages', $items());
        $this->assertArrayNotHasKey('Requests', $items());

        FollowRequest::query()->create(['requester_id' => $user->id, 'recipient_id' => $other->id, 'status' => FollowRequest::STATUS_ACCEPTED, 'responded_at' => now()]);
        $this->assertSame(0, $items()['Messages']);
    }

    public function test_the_invites_item_is_offered_only_to_people_who_can_invite_or_have_invited(): void
    {
        // Not the first account, which is always an administrator.
        User::factory()->admin()->create();
        $user = User::factory()->approved()->create();
        $labels = fn (): array => array_column($this->initialData($this->actingAs($user)->get('/me')->assertOk()->getContent())['navbar']['accountMenu']['items'], 'label');

        $this->assertNotContains('Invites', $labels());

        InviteGrant::factory()->create(['user_id' => $user->id, 'quantity' => 1, 'remaining' => 1]);
        $this->assertContains('Invites', $labels());
    }

    public function test_persona_user_account_menu_keeps_an_explicit_profile_link(): void
    {
        $user = User::factory()->approved()->create();
        InviteGrant::factory()->create(['user_id' => $user->id, 'quantity' => 2, 'remaining' => 2]);
        Character::factory()->for($user)->create();

        $payload = $this->initialData($this->actingAs($user)->get('/me')->assertOk()->getContent());
        $items = $payload['navbar']['accountMenu']['items'];

        $this->assertSame(['Profile', 'Your activity', 'Your media', 'Library', 'Hidden items', 'Settings', 'Invites', 'Log out'], array_column($items, 'label'));
        $this->assertSame('/me', $items[0]['href']);
        $this->assertSame('/me/activity', $items[1]['href']);
        $this->assertSame('/library', $items[3]['href']);
    }

    public function test_event_admin_has_one_gallery_link_and_only_enabled_admin_tools(): void
    {
        config(['instance.modules.events' => true, 'instance.modules.feed' => false, 'instance.modules.explore' => false,
            'instance.modules.galleries' => false, 'instance.modules.following' => false, 'instance.modules.stories' => false, 'instance.modules.interests' => false]);
        $admin = User::factory()->admin()->create();
        $navbar = $this->initialData($this->actingAs($admin)->get('/events')->assertOk()->getContent())['navbar'];
        $items = $navbar['adminMenu']['items'];

        $this->assertContains('/events', array_column($navbar['navItems'], 'href'));
        $this->assertNotContains('/events', array_column($items, 'href'));
        $this->assertSame(['Overview', 'People', 'Events', 'Moderation', 'Media tools', 'Site settings', 'Operations'], array_values(array_unique(array_column($items, 'section'))));
        $this->assertSame([
            'Event upload review' => '/events?review=1',
            'Manage attendees' => '/events/organizer',
            'Create event' => '/events/new',
        ], array_column(array_filter($items, fn (array $item): bool => $item['section'] === 'Events'), 'href', 'label'));
        $this->assertSame([], array_intersect(['Posts review', 'Story review', 'City list', 'Interests'], array_column($items, 'label')));
    }

    public function test_admin_navbar_menu_is_hydrated_from_blade(): void
    {
        $admin = User::factory()->admin()->create();

        $payload = $this->initialData($this->actingAs($admin)->get('/me')->assertOk()->getContent());

        $navbar = $payload['navbar'];

        $this->assertSame('Admin', $navbar['adminMenu']['label']);
        $this->assertSame([
            'Work queue',
            'Users',
            'Invites & signups',
            'Abuse reports',
            'Media review',
            'Story review',
            'Posts review',
            'Duplicate clusters',
            'Deleted content',
            'Thumbnails',
            'Features',
            'Static pages',
            'App icon & name',
            'Interests',
            'City list',
            'Email delivery',
            'Views & downloads',
            'Sign-in & admin activity',
        ], array_column($navbar['adminMenu']['items'], 'label'));
        $this->assertSame('/admin', $navbar['adminMenu']['items'][0]['href']);
        $this->assertSame('/admin/users', $navbar['adminMenu']['items'][1]['href']);
        $this->assertSame('Moderation', array_column($navbar['adminMenu']['items'], 'section', 'label')['Duplicate clusters']);
        $this->assertSame(0, $navbar['adminMenu']['badge']);

        // The total is on the menu; no page's own label carries a count.
        Report::factory()->targeting($admin)->create(['reporter_user_id' => $admin->id]);
        User::factory()->pendingApproval()->create();
        $menu = $this->initialData($this->get('/me')->assertOk()->getContent())['navbar']['adminMenu'];
        $this->assertSame(2, $menu['badge']);
        $this->assertContains('Abuse reports', array_column($menu['items'], 'label'));
    }

    public function test_admin_menu_is_withheld_from_an_admin_who_cannot_log_in(): void
    {
        // is_admin set, but the account is not yet approved — every admin route is
        // blocked by the admin-only gate, so the layout must not surface the Admin
        // menu or its total to it either.
        $pendingAdmin = User::factory()->admin()->pendingApproval()->create();

        // /pending-approval sits behind `auth` only (no approval gate), so it renders
        // the layout for an account the admin routes themselves block — the exact
        // surface where the bare isAdmin() flag would leak the Admin menu.
        $payload = $this->initialData($this->actingAs($pendingAdmin)->get('/pending-approval')->assertOk()->getContent());

        $this->assertFalse($payload['navbar']['isAdmin']);
        $this->assertNull($payload['navbar']['adminMenu']);
    }

    /**
     * @return array<string, mixed>
     */
    private function initialData(string $html): array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');

        /** @var array<string, mixed> $payload */
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        return $payload;
    }
}
