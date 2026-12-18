<?php

namespace Tests\Feature\Library;

use App\Enums\MediaPurpose;
use App\Enums\SiteFeature;
use App\Exceptions\UploadDestinationUnavailable;
use App\Models\Media;
use App\Models\User;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Server messages name the Library as the site does (Admin → Features), the
 * same name resources/js/instance.ts libraryTerms() gives the browser.
 */
class LibraryTermsTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string, array{string, string, string}> */
    public static function names(): iterable
    {
        yield 'Library' => ['library', 'Library', 'your Library'];
        yield 'My collection' => ['my_collection', 'My collection', 'My collection'];
    }

    #[DataProvider('names')]
    public function test_messages_use_the_site_library_name(string $preference, string $name, string $yours): void
    {
        config(['instance.modules.library' => true, 'instance.preferences.library_name' => $preference]);
        $features = app(SiteFeatures::class);
        $this->assertSame($name, $features->libraryName());
        $this->assertSame($yours, $features->yourLibrary());
        $this->assertStringStartsWith(ucfirst($yours).' is turned off on this site,', UploadDestinationUnavailable::describe(SiteFeature::Library));

        $owner = User::factory()->approved()->create(['library_enabled' => true]);
        $uploader = User::factory()->approved()->create();
        $recipient = User::factory()->approved()->create();
        $hash = str_repeat('a', 64);
        $kept = Media::factory()->for($owner)->approved()->create(['purpose' => MediaPurpose::Library, 'file_hash' => $hash, 'upload_status' => 'ready']);
        $owner->libraryItems()->create(['media_id' => $kept->id, 'source' => 'upload']);
        $this->actingAs($owner)->postJson('/api/library/uploads', [
            'type' => 'photo', 'filename' => 'again.jpg', 'content_type' => 'image/jpeg', 'size' => 8, 'file_hash' => $hash,
        ])->assertConflict()->assertJsonPath('message', "This file is already in {$yours}.");

        $saved = $this->postJson('/api/library/save', ['media_ulid' => Media::factory()->for($uploader)->approved()->create()->ulid])
            ->assertCreated()->json('data.ulid');
        $this->putJson("/api/library/items/{$saved}/sharing", ['user_ids' => [$recipient->id]])
            ->assertUnprocessable()->assertJsonPath('message', "Saved items stay private in {$yours}.");

        $collection = $owner->libraryCollections()->create(['name' => 'Family']);
        $owner->forceFill(['library_enabled' => false])->save();
        $this->putJson("/api/library/collections/{$collection->ulid}/sharing", ['user_ids' => [$recipient->id]])
            ->assertForbidden()->assertJsonPath('message', "Storage for {$yours} is not enabled for this account.");
        $this->assertSame(0, $collection->members()->count());
    }

    public function test_a_saved_name_applies_on_the_next_request_without_a_deployment(): void
    {
        config(['instance.modules.library' => true, 'instance.preferences.library_name' => 'library']);
        $this->assertSame('your Library', app(SiteFeatures::class)->yourLibrary());

        app(SiteFeatures::class)->save([], ['library_name' => 'my_collection'], app(SiteFeatures::class)->revision());
        app(SiteFeatures::class)->forgetMemo();

        $this->assertSame('My collection', app(SiteFeatures::class)->libraryName());
        $this->assertStringStartsWith('My collection is turned off', UploadDestinationUnavailable::describe(SiteFeature::Library));
    }
}
