<?php

namespace Tests\Feature\Uploads;

use App\Mcp\UploadConnection;
use App\Models\Media;
use App\Models\User;
use App\Services\Auth\SignIn;
use BWH\AuthManager\Services\ApiAuthorization\ApiCatalog;
use BWH\AuthManager\Services\ApiAuthorization\ApiSigningKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

class UploadAgentOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://photos.example.test/auth';

    private const PATH = '/api/mcp/uploads';

    private const RESOURCE = 'https://photos.example.test'.self::PATH;

    private User $owner;

    private ApiSigningKeys $keys;

    private string $grant;

    protected function setUp(): void
    {
        $before = $_ENV;
        $_ENV['UPLOAD_AGENT_OAUTH'] = 'true';
        try {
            parent::setUp();
        } finally {
            $_ENV = $before;
        }
        config([
            'bherila-auth.oauth_server.issuer' => self::ISSUER,
            'bherila-auth.oauth_server.resource' => self::RESOURCE,
        ]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        User::factory()->admin()->create(['id' => 100]);
        $this->owner = User::factory()->approved()->create([
            'oauth_provider' => SignIn::provider(), 'oauth_subject' => 'OpaqueSubjectA', 'library_enabled' => true,
        ]);
        $this->grant = (string) Str::uuid();
    }

    private function signingKeys(bool $available = true): void
    {
        $old = Passport::$keyPath;
        $path = sys_get_temp_dir().'/'.Str::uuid();
        Passport::$keyPath = $path;
        $this->beforeApplicationDestroyed(function () use ($path, $old) {
            Passport::$keyPath = $old;
            File::deleteDirectory($path);
        });
        $this->keys = new ApiSigningKeys;
        $this->keys->activate($this->keys->generate(), true);
        Http::preventStrayRequests();
        Http::fake([self::ISSUER.'/.well-known/jwks.json' => $available
            ? Http::response(['keys' => $this->keys->published()]) : Http::response([], 503)]);
    }

    private function token(array $changes = []): string
    {
        $now = now()->timestamp;

        return $this->keys->sign([
            'iss' => self::ISSUER, 'aud' => self::RESOURCE, 'sub' => $this->owner->oauth_subject,
            'scope' => 'mcp:use', 'grant_id' => $this->grant, 'client_id' => 'agent',
            'credential_version' => 1, 'recovery_epoch' => 1, 'jti' => (string) Str::uuid(),
            'iat' => $now, 'nbf' => $now, 'exp' => $now + 300, ...$changes,
        ]);
    }

    private function rpc(?string $token = null, array $params = []): TestResponse
    {
        return $this->postJson(self::PATH, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $params ? 'tools/call' : 'tools/list', 'params' => $params,
        ], $token ? ['Authorization' => 'Bearer '.$token] : []);
    }

    public function test_challenge_discovery_consent_catalog_and_manual_fallback_agree(): void
    {
        $path = '/.well-known/oauth-protected-resource'.self::PATH;
        $challenge = $this->rpc()->assertUnauthorized()->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata="https://photos.example.test'.$path.'"', $challenge);
        $this->getJson($path)->assertOk()->assertJsonPath('resource', self::RESOURCE)
            ->assertJsonPath('authorization_servers', [self::ISSUER])->assertJsonPath('scopes_supported', ['mcp:use']);
        $this->actingAs($this->owner)->get('/uploads/agent')->assertOk()->assertSee(self::RESOURCE)
            ->assertSee(self::ISSUER.'/oauth/agents/connections')->assertSee('Create 30-minute connection');
        $this->rpc(app(UploadConnection::class)->connect($this->owner))->assertOk();
        $this->assertSame(0, Artisan::call('upload-agent:catalog', ['--application' => 'photos']));
        $catalog = ApiCatalog::load(self::ISSUER, null, Artisan::output());
        $this->assertSame([], $catalog['errors']);
        $api = $catalog['apis']['vora-uploads'];
        $this->assertSame('photos', $api['application']);
        $this->assertSame('granted', $api['policy']['user_access']);
        $this->assertSame(self::RESOURCE, $api['resources']['mcp']['identifier']);
    }

    public function test_only_this_application_and_an_existing_eligible_identity_are_accepted(): void
    {
        $this->signingKeys();
        $token = $this->token();
        $this->postJson('/api/mcp/code', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'],
            ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->rpc($token)->assertOk()->assertJsonPath('result.tools.0.name', 'list_uploads');
        foreach ([
            ['aud' => self::ISSUER], ['iss' => 'https://other.example.test'], ['sub' => 'unknown'],
            ['scope' => 'identity:read'], ['recovery_epoch' => 0], ['grant_id' => null],
        ] as $changes) {
            $this->rpc($this->token($changes))->assertUnauthorized();
        }
        $this->assertDatabaseCount('users', 2);
        $this->owner->forceFill(['email_verified_at' => null])->saveQuietly();
        $this->rpc($token)->assertUnauthorized();
    }

    public function test_key_outage_does_not_prompt_for_reauthorization(): void
    {
        $this->signingKeys(false);
        $this->rpc($this->token())->assertStatus(503)->assertHeader('Retry-After', '60');
    }

    public function test_renewing_access_cannot_extend_a_pending_browser_review(): void
    {
        $this->signingKeys();
        $file = Media::factory()->for($this->owner)->approved()->unsubmitted()->create([
            'upload_batch' => (string) Str::uuid(), 'file_hash' => bin2hex(random_bytes(32)),
        ]);
        $token = $this->token();
        $response = $this->rpc($token, ['name' => 'preview_uploads', 'arguments' => [
            'files' => [$file->ulid], 'kind' => 'collection',
        ]])->assertOk();
        $proposal = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('confirmation', $proposal);
        $url = $proposal['review_url'];
        $confirmation = $this->actingAs($this->owner)->get($url)->assertOk()->viewData('confirmation');
        $connection = app(UploadConnection::class);
        [$owner, $review] = $connection->authenticate($token);
        config(['bherila-auth.oauth_server.issuer' => 'https://other.example.test']);
        $this->assertFalse($connection->active($owner, $review));
        config(['bherila-auth.oauth_server.issuer' => self::ISSUER]);
        $this->travel(4)->minutes();
        $this->get($url)->assertOk();
        $this->rpc($this->token())->assertOk();
        $this->travel(2)->minutes();
        $this->rpc($token)->assertUnauthorized();
        $this->post($url, compact('confirmation'))->assertConflict();
        $this->assertNull($file->refresh()->submitted_at);
    }
}
