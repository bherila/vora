<?php

namespace Tests\Feature\Account;

use App\Enums\MediaPurpose;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Accounts that already show something to other people count as set up when
 * the column arrives, so their next upload is not interrupted. The rest are
 * asked before their first upload, like a new account.
 */
class ProfileSetupBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_accounts_already_visible_to_others_are_marked_set_up(): void
    {
        $withPicture = User::factory()->approved()->create();
        $picture = Media::factory()->for($withPicture)->profilePicture()->create();
        $withPicture->forceFill(['profile_picture_media_id' => $picture->id])->save();
        $poster = User::factory()->approved()->create();
        Post::factory()->for($poster)->create();
        $uploader = User::factory()->approved()->create();
        Media::factory()->for($uploader)->create(['purpose' => MediaPurpose::Gallery]);
        $librarian = User::factory()->approved()->create();
        Media::factory()->for($librarian)->create(['purpose' => MediaPurpose::Library]);
        $browser = User::factory()->approved()->create();

        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_05_120000_add_profile_setup_at_to_users.php');
        $migration->down();
        $migration->up();

        $this->assertNotNull($withPicture->fresh()->profile_setup_at);
        $this->assertNotNull($poster->fresh()->profile_setup_at);
        $this->assertNotNull($uploader->fresh()->profile_setup_at);
        // Private library media is not shown to anyone, and browsing is not sharing.
        $this->assertNull($librarian->fresh()->profile_setup_at);
        $this->assertNull($browser->fresh()->profile_setup_at);
    }
}
