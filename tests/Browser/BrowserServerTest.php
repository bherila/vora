<?php

namespace Tests\Browser;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Models\Character;
use App\Models\Event;
use App\Models\Favorite;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\Setting;
use App\Models\SiteFeatureChange;
use App\Models\Story;
use App\Models\User;
use App\Services\Events\EventSettings;
use App\Services\FileStorageService;
use App\Services\Media\MediaObjectKeys;
use App\Services\Media\ShareLinkService;
use App\Services\Story\StoryService;
use App\Services\UserAccountService;
use App\Support\SiteFeatures;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * A test-only request worker for the loopback browser bridge. One PHP process
 * retains the SQLite in-memory connection throughout both browser sessions.
 * This directory is deliberately outside the default PHPUnit test suites.
 */
class BrowserServerTest extends TestCase
{
    use RefreshDatabase;

    public function test_browser_request_worker(): void
    {
        if (getenv('VORA_BROWSER_WORKER') !== '1') {
            $this->markTestSkipped('Started only by the browser test bridge.');
        }

        $this->assertDatabaseIsSafe();
        $this->app->instance(Vite::class, new Vite);
        // Keep real CSRF middleware active instead of Laravel's unit-test bypass.
        $this->app->instance('env', 'browser-testing');
        config([
            'app.url' => 'http://127.0.0.1:4187',
            'session.driver' => 'database',
            'session.connection' => 'sqlite',
            'session.domain' => null,
            'session.secure' => false,
        ]);
        $admin = User::factory()->admin()->create(['display_name' => 'Browser Admin']);
        $defaultInstance = config('instance');
        Notification::fake([VerifyEmail::class]);
        // Sign-in goes through the identity provider. This worker plays the
        // provider's two back-channel endpoints: the browser still runs vora's
        // real /login redirect, state check and /oauth/callback, and the
        // authorization code it brings back names the account to sign in.
        config([
            'bherila-auth.oauth_client.provider' => 'browser',
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'browser-client',
            'bherila-auth.oauth_client.client_secret' => 'browser-secret',
            'bherila-auth.oauth_client.redirect_uri' => 'http://127.0.0.1:4187/oauth/callback',
        ]);
        Http::fake([
            'https://id.example.test/oauth/token' => static fn (ClientRequest $request) => Http::response([
                'access_token' => (string) ($request->data()['code'] ?? ''), 'token_type' => 'Bearer', 'expires_in' => 3600,
            ]),
            'https://id.example.test/api/oauth/user' => static function (ClientRequest $request) {
                $code = substr($request->header('Authorization')[0] ?? '', strlen('Bearer '));
                $email = base64_decode(strtr($code, '-_', '+/'), true);
                $user = User::query()->where('email', is_string($email) ? $email : '')->firstOrFail();
                // A provider account is bound by subject, never adopted by email.
                if ($user->oauth_subject === null) {
                    $user->forceFill(['oauth_provider' => 'browser', 'oauth_subject' => 'browser-'.$user->id])->save();
                }

                return Http::response(['sub' => $user->oauth_subject, 'name' => $user->name, 'email' => $user->email,
                    'email_verified' => true, 'credential_version' => 1]);
            },
        ]);
        // Object storage is faked; media requests still use normal policies
        // and protected asset routes, including after access is revoked.
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGMwmDnzPwAEwQJir+BoFQAAAABJRU5ErkJggg==', true);
        // A 400×300 picture: green 300×220 at (50, 40) inside a magenta border,
        // served for the photo-border fixtures (their object keys are listed).
        $bordered = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAZAAAAEsCAIAAABi1XKVAAAEQ0lEQVR42u3U0QkAIAxDwYzjEE7sknUEP1vh4CYI4aVSAF+ICQDBAhAsQLAABAtAsADBAhAsAMECBAtAsAAECxAsAMECECxAsAAEC0CwAMECECwAwQIEC0CwAAQLECwAwQIQLECwAAQLECwrAIIFIFiAYAEIFoBgAYIFIFgAggUIFoBgPa2zgUaCJVggWIIFCJZggWAJlmCBYAkWIFiCBYIlWIIFgiVYgGAJFgiWYAkWCJZgAYIlWCBYgiVYIFiCBQiWYIFgCZbHgGAJFiBYggWCJViAYAkWIFiCBYIlWIBgCRYgWIIFgiVYgGAJFiBYggWCJViAYAkWCJZgCRYIlmABgiVYIFiCJVggWIIFCJZggWAJlmCBYAkWIFiCBYIlWIIFgiVYgGAJFgiWYAkWCJZgAYIlWCBYggUIlmABgiVYIFiCBQiWYAGCJVggWIIFCJZgAYIlWCBYggUIlmABgiVYIFiCBQiWYIFgCZZggWAJFiBYggWCJViCBYIlWIBgCRYIlmAJFgiWYAGCJVggWIIlWCBYggUIlmCBYAmWYIFgCRYgWIIFgiVYgGAJFiBYggWCJViAYAkWIFiCBYIlWIBgCRYgWIIFgiVYgGAJFiBYggWCJViAYAkWCJZgCRYIlmABgiVYIFiCJVggWIIFCJZggWAJlmCBYAkWIFiCBYIlWIIFgiVYgGAJFgiWYAkWCJZgAYIlWCBYggUIlmABgiVYIFiCBQiWYAGCJVggWIIFCJZgAYIlWCBYggUIlmABgiVYIFiCBQiWYIFgCZZggWAJFiBYggWCJViCBYIlWIBgCRYIlmAJFgiWYAGCJVggWIIlWCBYggUIlmCBYAmWYIFgCRYgWIIFgiVYgGAJFiBYggWCJViAYAkWIFiCBYIlWIBgCRYgWIIFgiVYgGAJFiBYggWCJViAYAkWCJZgCRYIlmABgiVYIFiCJVggWIIFCJZggWAJlmCBYAkWIFiCBYIlWIIFgiVYgGAJFgiWYAkWCJZgAYIlWCBYggUIlmABgiVYIFiCBQiWYAGCJVggWIIFCJZgAYIlWCBYggUIlmABgiVYIFiCBQiWYIFgCZZggWAJFiBYggWCJViCBYIlWIBgCRYIlmAJFgiWYAGCJVggWIIlWCBYggUIlmCBYAmWYIFgCRYgWIIFgiVYgGAJFiBYggWCJViAYAkWIFiCBYIlWIBgCRYgWIIFgiVYgGAJFiBYggWCJViAYAkWCJZgCRYIlmABgiVYIFiCJVggWIIFCJZggWAJlmCBYAkWIFiCBYIlWIIFgiVYgGAJFgiWYLkLCJZgAYIlWCBYggUI1vRgAQgWIFgAggUgWIBgAQgWgGABggUgWIBgAQgWgGABggUgWACCBQgWgGABCBYgWACCBSBYgGABCBaAYAGCBSBYAIIFCBaAYAEIFiBYAIIFIFiAYAEIFiBYJgAEC0CwAMECGO4CnyxMDdve9DIAAAAASUVORK5CYII=', true);
        $borderedKeys = [];
        $bytesFor = static function (string $key) use (&$borderedKeys, $bordered, $image): string {
            return in_array($key, $borderedKeys, true) ? $bordered : $image;
        };
        $storage = \Mockery::mock(FileStorageService::class);
        // Owners are shown signed storage URLs; here each one is the asset
        // route of the same variant, so a journey can tell which was loaded.
        $storage->shouldReceive('getSignedViewUrl')->andReturnUsing(function (string $disk, string $key): string {
            foreach (['object_key' => 'original', 'display_key' => 'display', 'thumbnail_key' => 'thumbnail'] as $column => $variant) {
                $media = Media::query()->where($column, $key)->first();
                if ($media !== null) {
                    return route('media.asset', ['ulid' => $media->ulid, 'variant' => $variant], false);
                }
            }

            throw new \RuntimeException("No browser fixture stores {$key}.");
        });
        // The admin list links each approved video's source for download.
        $storage->shouldReceive('getSignedDownloadUrl')->andReturnUsing(static fn (string $disk, string $key): string => '/__browser/download/'.rawurlencode($key));
        $storage->shouldReceive('getFileSize')->andReturnUsing(static fn (string $disk, string $key): int => strlen($bytesFor($key)));
        // Fixture keys are opaque, but there is no storage to redirect to.
        $storage->shouldReceive('providesDirectUrls')->andReturn(false);
        $storage->shouldReceive('objectMetadata')->andReturnUsing(static fn (string $disk, string $key): array => ['size' => strlen($bytesFor($key)), 'last_modified' => null, 'etag' => md5($bytesFor($key))]);
        $storage->shouldReceive('deleteFile')->andReturn(true);
        $storage->shouldReceive('deleteDirectory')->andReturn(true);
        // Missing mappings represent videos still processing. One deliberately
        // invalid manifest exercises the real player's fatal-error handling.
        $storage->shouldReceive('get')->andReturnUsing(static function (string $disk, string $key): ?string {
            return $key === 'by-id/browser-broken/master.m3u8' ? 'Invalid browser-test manifest' : null;
        });
        $storage->shouldReceive('readStream')->andReturnUsing(static function (string $disk, string $key) use ($bytesFor): mixed {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, $bytesFor($key));
            rewind($stream);

            return $stream;
        });
        $this->app->instance(FileStorageService::class, $storage);
        $this->emit(['ready' => true]);
        $requests = 0;

        while (($line = fgets(STDIN)) !== false) {
            $input = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $requests++;

            // Every test signs in from 127.0.0.1, so a whole suite would share
            // one per-IP bucket on throttled routes such as /oauth/callback.
            // Each test starts by requesting its fixtures: begin it with an
            // empty cache, rate-limit counters included (the limiter uses the
            // default store, an array store in this process).
            if ($input['path'] === '/__browser/fixtures') {
                $this->app['cache']->store()->flush();
            }

            if ($input['path'] === '/__browser/fixtures') {
                config(['instance' => $defaultInstance, 'media.photo_borders' => 'off']);
                // A journey that saved site features leaves the next one the
                // deployment defaults, as a fresh installation would have.
                Setting::query()->where('key', SiteFeatures::SETTING_KEY)->delete();
                SiteFeatureChange::query()->delete();
            }

            if ($input['path'] === '/__browser/site-features-fixtures') {
                // Two accounts that follow each other, so Messages is in their menu.
                $alice = User::query()->findOrFail($input['headers']['x-browser-owner'] ?? '');
                $bob = User::query()->findOrFail($input['headers']['x-browser-peer'] ?? '');
                foreach ([[$alice, $bob], [$bob, $alice]] as [$requester, $recipient]) {
                    FollowRequest::query()->create(['requester_id' => $requester->id, 'recipient_id' => $recipient->id, 'status' => FollowRequest::STATUS_ACCEPTED, 'responded_at' => now()]);
                }
                $this->emitJson($input['id'], ['admin' => ['id' => $admin->id, 'email' => $admin->email]]);

                continue;
            }

            if ($input['path'] === '/__browser/border-fixtures') {
                // Shown without their border: the crop is stored as the image
                // worker would have measured it (green 300×220 at 50, 40).
                config(['media.photo_borders' => 'on']);
                $owner = User::query()->findOrFail($input['headers']['x-browser-owner'] ?? '');
                $photo = Media::factory()->for($owner)->approved()->create([
                    'thumbnail_key' => 'border/'.str()->ulid().'.jpg',
                    'title' => 'Letterboxed screenshot', 'mime_type' => 'image/png', 'size_bytes' => strlen($bordered),
                    'photo_border' => [
                        'crop' => ['x' => 0.125, 'y' => 0.133333, 'width' => 0.75, 'height' => 0.733333],
                        'aspect_ratio' => 1.363636,
                    ],
                    'photo_border_kept' => 0.55,
                ]);
                $owner->forceFill(['share_links_enabled' => true])->save();
                $share = app(ShareLinkService::class)->create($owner, $photo, 1, includePreview: true);
                array_push($borderedKeys, ...array_values(array_filter([
                    $photo->object_key, $photo->reviewed_object_key, $photo->thumbnail_key, $photo->reviewed_thumbnail_key,
                ])));
                $this->emitJson($input['id'], [
                    'admin' => ['id' => $admin->id, 'email' => $admin->email],
                    'sharePath' => '/s/'.$share['token'],
                    'photo' => ['id' => $photo->id, 'ulid' => $photo->ulid, 'title' => $photo->title],
                ]);

                continue;
            }

            if ($input['path'] === '/__browser/media-fixtures') {
                $persona = Character::query()->findOrFail($input['headers']['x-browser-persona'] ?? '');
                $media = [];
                foreach (['account' => null, 'persona' => $persona->id] as $name => $characterId) {
                    $item = Media::factory()->approved()->create([
                        'user_id' => $persona->user_id,
                        'character_id' => $characterId,
                        'title' => "{$name} followers image",
                        'mime_type' => 'image/png',
                        'size_bytes' => strlen($image),
                        'audience' => Audience::Followers,
                    ]);
                    // Viewers load this display copy, never the original.
                    $item->forceFill(['display_key' => MediaObjectKeys::display($item->ulid)])->save();
                    $media[$name] = ['ulid' => $item->ulid, 'title' => $item->title];
                }
                $this->emitJson($input['id'], $media);

                continue;
            }

            if ($input['path'] === '/__browser/content-fixtures') {
                $owner = User::query()->findOrFail($input['headers']['x-browser-owner'] ?? '');
                $longForm = Story::factory()->for($owner)->readable()->create([
                    'title' => 'The lighthouse journal',
                    'body' => "## A quiet harbor\n\nThe lantern guided us home.",
                ]);
                $adventure = Story::factory()->for($owner)->cyoa()->readable()->create([
                    'title' => 'Paths through the harbor',
                ]);
                $this->app->make(StoryService::class)->saveGraph($adventure, [
                    ['key' => 'start', 'title' => 'The crossroads', 'body' => 'Choose your route.', 'is_start' => true],
                    ['key' => 'dock', 'title' => 'At the dock', 'body' => 'A boat waits in the moonlight.'],
                ], [
                    ['from' => 'start', 'to' => 'dock', 'label' => 'Visit the dock', 'position' => 0],
                    ['from' => 'start', 'to' => null, 'label' => 'Stay ashore', 'position' => 1],
                ]);
                $media = [
                    'pending' => Media::factory()->for($owner)->create(['title' => 'Photo awaiting review']),
                    'rejected' => Media::factory()->for($owner)->rejected()->create([
                        'title' => 'Photo withheld from readers',
                        'moderation_notes' => 'Private moderator note',
                    ]),
                    'uploading' => Media::factory()->for($owner)->pendingUpload()->create(['title' => 'Unfinished upload']),
                    'processing' => Media::factory()->for($owner)->video()->approved()->create(['title' => 'Video awaiting transcoding']),
                    'broken' => Media::factory()->for($owner)->video()->approved()->create([
                        'title' => 'Video with unavailable stream',
                        'hls_content_id' => 'browser-broken',
                    ]),
                ];
                $this->emitJson($input['id'], [
                    'admin' => ['id' => $admin->id, 'email' => $admin->email],
                    'stories' => [
                        'longForm' => ['id' => $longForm->id, 'ulid' => $longForm->ulid],
                        'adventure' => ['id' => $adventure->id, 'ulid' => $adventure->ulid],
                    ],
                    'media' => array_map(static fn (Media $item): array => ['id' => $item->id, 'ulid' => $item->ulid, 'title' => $item->title], $media),
                ]);

                continue;
            }

            if ($input['path'] === '/__browser/library-fixtures') {
                $owner = User::query()->findOrFail($input['headers']['x-browser-owner'] ?? '');
                $saver = User::query()->findOrFail($input['headers']['x-browser-saver'] ?? '');
                foreach ([$owner, $saver] as $user) {
                    $user->forceFill(['library_enabled' => true])->save();
                }
                $suffix = $input['headers']['x-browser-name-suffix'] ?? '';
                $persona = Character::factory()->for($owner)->create([
                    'display_name' => trim('Library related persona '.$suffix), 'is_linked' => false,
                ]);
                $media = Media::factory()->for($owner)->approved()->create([
                    'title' => 'Shared library photo', 'mime_type' => 'image/png', 'size_bytes' => strlen($image),
                ]);
                $this->emitJson($input['id'], ['media' => ['ulid' => $media->ulid], 'persona' => ['ulid' => $persona->ulid, 'display_name' => $persona->display_name]]);

                continue;
            }

            if ($input['path'] === '/__browser/event-fixtures') {
                config(['instance' => [
                    'profile' => 'event',
                    'modules' => array_fill_keys(['events', 'library', 'favorites'], true)
                        + array_fill_keys(['personas', 'stories', 'chat', 'feed', 'explore', 'galleries', 'following', 'interests'], false),
                    'preferences' => ['guest_home' => 'event_welcome', 'library_access' => 'everyone', 'library_name' => 'my_collection'],
                ]]);
                $owner = User::query()->findOrFail($input['headers']['x-browser-owner'] ?? '');
                $saver = User::query()->findOrFail($input['headers']['x-browser-saver'] ?? '');
                $suffix = $input['headers']['x-browser-name-suffix'] ?? '';
                $event = Event::create(['name' => trim('Welcome party '.$suffix), 'visibility' => 'everyone', 'timezone' => 'UTC']);
                $privateEvent = Event::create(['name' => 'Private shower', 'visibility' => 'specific', 'timezone' => 'UTC']);
                $privateEvent->members()->attach($owner);
                $media = [];
                foreach (range(1, 12) as $index) {
                    $item = Media::factory()->for($owner)->approved()->create([
                        'title' => trim('Welcome photo '.$index.' '.$suffix), 'purpose' => MediaPurpose::Event,
                        'event_id' => $event->id, 'mime_type' => 'image/png',
                        'audience' => Audience::Everyone, 'discoverable' => false, 'size_bytes' => strlen($image),
                    ]);
                    // The Event viewer shows (and prefetches) display copies.
                    $item->forceFill([
                        'display_key' => MediaObjectKeys::display($item->ulid),
                        'thumbnail_key' => MediaObjectKeys::thumbnail($item->ulid),
                        // Photos two and three share a card with two originals, and
                        // photos five to ten one with six, more than the strip shows.
                        'photo_group_ulid' => match (true) {
                            $index === 3 => $media[1]['ulid'],
                            $index >= 6 && $index <= 10 => $media[4]['ulid'],
                            default => null,
                        },
                    ])->save();
                    $media[] = ['id' => $item->id, 'ulid' => $item->ulid, 'title' => $item->title];
                }
                Favorite::create(['user_id' => $saver->id, 'favoritable_type' => (new Media)->getMorphClass(), 'favoritable_id' => $media[0]['id']]);
                $this->app->make(EventSettings::class)->setFeaturedCuratorIds([$saver->id]);
                $this->emitJson($input['id'], [
                    'event' => ['ulid' => $event->ulid, 'name' => $event->name],
                    'private_event' => ['ulid' => $privateEvent->ulid], 'media' => $media,
                    'admin' => ['id' => $admin->id, 'email' => $admin->email],
                ]);

                continue;
            }

            if ($input['path'] === '/__browser/library-purge-uploader') {
                $owner = User::query()->findOrFail($input['headers']['x-browser-owner'] ?? '');
                $this->app->make(UserAccountService::class)->purge($owner);
                $this->emitJson($input['id'], ['purged' => true]);

                continue;
            }

            if ($input['path'] === '/__browser/fixtures') {
                $users = [];
                foreach (['Alice', 'Bob'] as $name) {
                    $suffix = $input['headers']['x-browser-name-suffix'] ?? '';
                    $user = User::factory()->approved()->create([
                        'display_name' => trim($name.' '.$suffix),
                        'is_admin' => false,
                        // Journeys share as accounts that have already said how
                        // people see them, unless they test that first step.
                        'profile_setup_at' => ($input['headers']['x-browser-profile-setup'] ?? '') === 'pending' ? null : now(),
                    ]);
                    $users[strtolower($name)] = ['id' => $user->id, 'email' => $user->email];
                }
                $this->emit(['id' => $input['id'], 'status' => 200, 'headers' => [], 'body' => base64_encode(json_encode($users, JSON_THROW_ON_ERROR))]);

                continue;
            }

            // A fresh request needs fresh auth/session/scoped state. Persisted
            // sessions live in the same in-memory database as the app's data.
            $this->app['auth']->forgetGuards();
            $this->app['session']->forgetDrivers();
            $this->app->forgetInstance('session.store');
            // The redirector captures the session store it was built with, so a
            // kept one would read and write an earlier request's session.
            $this->app->forgetInstance('redirect');
            $this->app['cookie']->flushQueuedCookies();
            $this->app->forgetScopedInstances();
            Facade::clearResolvedInstances();

            $server = ['REMOTE_ADDR' => '127.0.0.1', 'SERVER_PORT' => '4187'];
            foreach ($input['headers'] as $name => $value) {
                $key = strtoupper(str_replace('-', '_', $name));
                $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $value;
            }
            $cookies = [];
            foreach (explode(';', $input['headers']['cookie'] ?? '') as $cookie) {
                if (str_contains($cookie, '=')) {
                    [$name, $value] = explode('=', trim($cookie), 2);
                    $cookies[$name] = urldecode($value);
                }
            }
            $request = Request::create(
                'http://127.0.0.1:4187'.$input['path'],
                $input['method'], [], $cookies, [], $server,
                base64_decode($input['body'], true),
            );
            $kernel = $this->app->make(Kernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            if ($response instanceof StreamedResponse) {
                ob_start();
                $response->sendContent();
                $body = ob_get_clean();
            } else {
                $body = $response->getContent();
            }
            $this->emit([
                'id' => $input['id'],
                'status' => $response->getStatusCode(),
                'headers' => $response->headers->allPreserveCaseWithoutCookies(),
                'cookies' => array_map(strval(...), $response->headers->getCookies()),
                'body' => base64_encode($body),
            ]);
        }

        $this->assertGreaterThan(0, $requests);
    }

    /** @param array<string, mixed> $message */
    private function emit(array $message): void
    {
        fwrite(STDOUT, 'VORA_BROWSER_JSON '.json_encode($message, JSON_THROW_ON_ERROR)."\n");
    }

    /** @param array<string, mixed> $data */
    private function emitJson(int $id, array $data): void
    {
        $this->emit(['id' => $id, 'status' => 200, 'headers' => [], 'body' => base64_encode(json_encode($data, JSON_THROW_ON_ERROR))]);
    }
}
