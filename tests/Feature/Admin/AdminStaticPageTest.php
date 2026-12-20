<?php

namespace Tests\Feature\Admin;

use App\Models\StaticPage;
use App\Models\User;
use App\Support\DefaultStaticPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminStaticPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'slug' => 'about-us',
            'title' => 'About Us',
            'body_markdown' => 'Hello.',
            'is_published' => true,
            'show_in_footer' => false,
            'sort_order' => 0,
        ], $overrides);
    }

    public function test_creating_a_page_with_an_existing_slug_is_rejected_with_422(): void
    {
        $admin = User::factory()->admin()->create();
        StaticPage::query()->create($this->payload([
            'variables' => json_encode([], JSON_THROW_ON_ERROR),
        ]));

        // A clashing slug should validate as 422, not surface the database's
        // unique-index integrity exception as a 500.
        $this->actingAs($admin)->postJson('/api/admin/pages', $this->payload(['title' => 'Another']))
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('slug');
    }

    public function test_updating_a_page_keeps_its_own_slug(): void
    {
        $admin = User::factory()->admin()->create();
        $page = StaticPage::query()->create($this->payload([
            'variables' => json_encode([], JSON_THROW_ON_ERROR),
        ]));

        // Re-saving with the same slug must not trip the unique rule on itself.
        $this->actingAs($admin)->putJson("/api/admin/pages/{$page->id}", $this->payload(['title' => 'Updated']))
            ->assertOk()
            ->assertJsonPath('data.title', 'Updated');
    }

    public function test_seeding_defaults_creates_only_missing_pages_and_leaves_edited_ones_untouched(): void
    {
        $admin = User::factory()->admin()->create();
        $edited = StaticPage::query()->create($this->payload([
            'slug' => 'privacy',
            'title' => 'Our privacy promise',
            'body_markdown' => 'Edited by an administrator.',
            'variables' => json_encode(['last_updated' => 'January 1, 2026'], JSON_THROW_ON_ERROR),
            'show_in_footer' => true,
            'footer_label' => 'Privacy',
            'sort_order' => 5,
        ]));
        $before = $edited->fresh()->getAttributes();

        $this->actingAs($admin)->postJson('/api/admin/pages/seed-defaults')
            ->assertOk()
            ->assertJsonPath('data.created', [
                ['slug' => 'home', 'title' => DefaultStaticPages::get('home')['title']],
                ['slug' => 'terms', 'title' => 'Terms of Service'],
            ])
            ->assertJsonPath('data.unchanged', [['slug' => 'privacy', 'title' => 'Our privacy promise']]);

        $this->assertSame($before, $edited->fresh()->getAttributes());
        $this->assertSame(DefaultStaticPages::get('terms')['body_markdown'], StaticPage::query()->where('slug', 'terms')->value('body_markdown'));
        $this->assertSame(3, StaticPage::query()->count());

        // Seeding again adds nothing and changes nothing.
        $this->actingAs($admin)->postJson('/api/admin/pages/seed-defaults')
            ->assertOk()
            ->assertJsonPath('data.created', [])
            ->assertJsonCount(3, 'data.unchanged');
        $this->assertSame($before, $edited->fresh()->getAttributes());
    }

    public function test_the_index_lists_the_default_pages(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->getJson('/api/admin/pages')
            ->assertOk()
            ->assertJsonPath('defaults.1', ['slug' => 'privacy', 'title' => 'Privacy Policy'])
            ->assertJsonCount(3, 'defaults');
    }

    public function test_seeding_defaults_is_admin_only(): void
    {
        User::factory()->admin()->create(); // Account 1 is always an administrator.
        $member = User::factory()->approved()->create();

        $this->actingAs($member)->postJson('/api/admin/pages/seed-defaults')->assertForbidden();
        $this->assertSame(0, StaticPage::query()->count());
    }
}
