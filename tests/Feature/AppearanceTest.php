<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AppearanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_pages_ask_browsers_and_extensions_not_to_recolor_them(): void
    {
        $this->assertOwnsItsThemes($this->get('/')->assertOk()->getContent());
    }

    public function test_the_standalone_event_page_uses_the_same_theme_setup(): void
    {
        $this->assertOwnsItsThemes(view('events.unavailable')->render());
    }

    /** Checks the served HTML: tags added later by JavaScript would be too late. */
    private function assertOwnsItsThemes(string $html): void
    {
        $head = Str::before($html, '</head>');

        $this->assertSame(1, substr_count($head, '<meta name="color-scheme" content="light dark">'));
        $this->assertSame(1, substr_count($head, '<meta name="darkreader-lock">'));
        $this->assertStringContainsString("localStorage.getItem('theme')", $head);
    }
}
