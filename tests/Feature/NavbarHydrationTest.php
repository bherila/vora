<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\FollowRequest;
use App\Models\InviteGrant;
use App\Models\Report;
use App\Models\User;
use App\Services\Admin\AdminMenu;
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

    public function test_event_admin_has_one_gallery_link(): void
    {
        config(['instance.modules.events' => true, 'instance.modules.feed' => false, 'instance.modules.explore' => false,
            'instance.modules.galleries' => false, 'instance.modules.following' => false, 'instance.modules.stories' => false, 'instance.modules.interests' => false]);
        $admin = User::factory()->admin()->create();
        $navbar = $this->initialData($this->actingAs($admin)->get('/events')->assertOk()->getContent())['navbar'];

        $this->assertContains('/events', array_column($navbar['navItems'], 'href'));
        $sections = array_column(app(AdminMenu::class)->sections(request(), null), 'items', 'label');
        $this->assertSame(['', 'People', 'Events', 'Moderation', 'Media tools', 'Site settings', 'Operations'], array_keys($sections));
        $this->assertSame([
            'Event upload review' => '/events?review=1',
            'Manage attendees' => '/events/organizer',
            'Create event' => '/events/new',
        ], array_column($sections['Events'], 'href', 'label'));
        $this->assertSame([], array_intersect(['Posts review', 'Story review', 'City list', 'Interests'], array_column(array_merge(...array_values($sections)), 'label')));
    }

    public function test_admin_navbar_menu_is_hydrated_from_blade(): void
    {
        $admin = User::factory()->admin()->create();

        $payload = $this->initialData($this->actingAs($admin)->get('/me')->assertOk()->getContent());

        $navbar = $payload['navbar'];

        $this->assertSame(['label' => 'Admin', 'href' => '/admin', 'badge' => 0], $navbar['adminMenu']);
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
            'Media processing',
            'Features',
            'Appearance',
            'Static pages',
            'Interests',
            'City list',
            'Email delivery',
            'Views & downloads',
            'Sign-in & admin activity',
        ], array_column(array_merge(...array_column(app(AdminMenu::class)->sections(request(), null), 'items')), 'label'));

        Report::factory()->targeting($admin)->create(['reporter_user_id' => $admin->id]);
        User::factory()->pendingApproval()->create();
        $this->assertSame(2, $this->initialData($this->get('/me')->assertOk()->getContent())['navbar']['adminMenu']['badge']);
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

    public function test_the_page_finder_gives_a_member_shortcuts_and_no_admin_pages(): void
    {
        User::factory()->admin()->create();
        $user = User::factory()->approved()->create();
        $finder = $this->initialData($this->actingAs($user)->get('/me')->assertOk()->getContent())['navbar']['finder'];

        $this->assertSame([
            'Upload media' => '/upload',
            'Edit profile' => '/me/edit',
            'Privacy check' => '/me/privacy',
            'New persona' => '/personas/new',
        ], array_column($finder['pages'], 'href', 'label'));
        $this->assertSame([], $finder['admin']);
        foreach ($finder['pages'] as $page) {
            $this->get($page['href'])->assertOk();
        }
    }

    public function test_the_page_finder_leaves_out_pages_of_features_that_are_off(): void
    {
        config(['instance.modules.galleries' => false, 'instance.modules.personas' => false, 'instance.modules.events' => false, 'instance.modules.library' => false]);
        User::factory()->admin()->create();
        $user = User::factory()->approved()->create();

        $this->assertSame([], $this->initialData($this->actingAs($user)->get('/user/settings')->assertOk()->getContent())['navbar']['finder']['pages']);
        $this->get('/upload')->assertNotFound();
    }

    public function test_the_page_finder_gives_an_administrator_every_admin_page(): void
    {
        $admin = User::factory()->admin()->create();
        $finder = $this->initialData($this->actingAs($admin)->get('/me')->assertOk()->getContent())['navbar']['finder'];
        $labels = static fn (array $sections): array => array_column(array_merge(...array_column($sections, 'items')), 'label');

        $this->assertSame($labels(app(AdminMenu::class)->sections(request(), null)), $labels($finder['admin']));
        $this->assertContains('Users', $labels($finder['admin']));
    }

    public function test_there_is_no_page_finder_for_a_guest_or_an_account_held_at_a_gate(): void
    {
        $this->assertNull($this->initialData($this->get('/')->assertOk()->getContent())['navbar']['finder']);

        User::factory()->admin()->create();
        $pendingAdmin = User::factory()->admin()->pendingApproval()->create();
        $banned = User::factory()->approved()->banned()->create();
        $this->assertNull($this->initialData($this->actingAs($pendingAdmin)->get('/pending-approval')->assertOk()->getContent())['navbar']['finder']);
        $this->assertNull($this->initialData($this->actingAs($banned)->get('/account/banned')->assertOk()->getContent())['navbar']['finder']);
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
