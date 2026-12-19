<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\SignIn;
use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\RegisteredApplication;
use BWH\AuthManager\Services\ApiAuthorization\ApiCatalog;
use BWH\AuthManager\Services\ApiAuthorization\ApiSigningKeys;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EmbeddedAuthTestCase;

final class EmbeddedUploadAgentTest extends EmbeddedAuthTestCase
{
    protected const ORIGIN = 'https://photos.example.test';

    protected function setUp(): void
    {
        $before = $_ENV;
        $_ENV['AUTH_MANAGER_API_AGENTS'] = $_ENV['UPLOAD_AGENT_OAUTH'] = 'true';
        $_ENV['OAUTH_PROVIDER_URL'] = self::ORIGIN.'/auth';
        try {
            parent::setUp();
        } finally {
            $_ENV = $before;
        }
    }

    public function test_consent_and_renewal_at_the_mounted_provider_authorize_only_the_upload_tools(): void
    {
        $issuer = self::ORIGIN.'/auth';
        $resource = self::ORIGIN.'/api/mcp/uploads';
        $this->assertSame(0, Artisan::call('upload-agent:catalog'));
        config(['auth-manager.api_catalog' => ApiCatalog::load($issuer, null, Artisan::output())]);
        [$person, $client] = $this->grantedClient();
        app(EmbeddedContext::class)->run(function () use ($client) {
            $keys = new ApiSigningKeys;
            $keys->activate($keys->generate(), true);
            RegisteredApplication::create([
                'key' => 'vora', 'name' => 'Vora', 'launch_url' => self::ORIGIN.'/login', 'enabled' => true,
            ])->clients()->attach($client->id);
        });
        User::factory()->approved()->create([
            'oauth_provider' => SignIn::provider(), 'oauth_subject' => $person->providerSubject(),
        ]);
        $this->getJson('/.well-known/oauth-protected-resource/api/mcp/uploads')->assertOk()
            ->assertJsonPath('authorization_servers', [$issuer])->assertJsonPath('resource', $resource);
        $this->getJson('/.well-known/oauth-authorization-server/auth')->assertOk()->assertJsonPath('issuer', $issuer);
        $jwks = $this->getJson('/auth/.well-known/jwks.json')->assertOk()->json();
        Http::fake([$issuer.'/.well-known/jwks.json' => Http::response($jwks)]);
        $uri = 'http://127.0.0.1:3210/callback';
        $id = $this->postJson('/auth/oauth/agents/register', [
            'client_name' => 'Organizer', 'redirect_uris' => [$uri],
        ])->assertCreated()->json('client_id');
        $verifier = Str::random(64);
        $authorize = '/auth/oauth/agents/authorize?'.http_build_query([
            'client_id' => $id, 'response_type' => 'code', 'redirect_uri' => $uri,
            'code_challenge_method' => 'S256', 'scope' => 'mcp:use', 'resource' => $resource,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]);
        $login = $this->freshRequest()->get($authorize)->assertRedirect();
        $session = 'auth_manager_session';
        $loggedIn = $this->freshRequest()->withCookie($session, $login->getCookie($session)->getValue())
            ->post('/auth/login', ['email' => $person->email, 'password' => self::PASSWORD])->assertRedirect();
        $consent = $this->freshRequest()->withCookie($session, $loggedIn->getCookie($session)->getValue())
            ->get($authorize)->assertOk()->assertSee('Read upload metadata');
        $approved = $this->freshRequest()->withCookie($session, $consent->getCookie($session)->getValue())
            ->post('/auth/oauth/agents/authorize', ['decision' => 'approve', 'nonce' => $consent->viewData('nonce')])->assertStatus(303);
        parse_str(parse_url($approved->headers->get('Location'), PHP_URL_QUERY), $query);
        $form = ['Content-Type' => 'application/x-www-form-urlencoded'];
        $tokens = $this->freshRequest()->post('/auth/oauth/agents/token', [
            'client_id' => $id, 'grant_type' => 'authorization_code', 'code' => $query['code'],
            'code_verifier' => $verifier, 'redirect_uri' => $uri, 'resource' => $resource,
        ], $form)->assertOk()->json();
        $tools = fn ($token) => $this->freshRequest()->postJson('/api/mcp/uploads', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => [],
        ], ['Authorization' => 'Bearer '.$token]);
        $tools($tokens['access_token'])->assertOk()->assertJsonPath('result.tools.0.name', 'list_uploads');
        $this->travel(6)->minutes();
        $tools($tokens['access_token'])->assertUnauthorized();
        $renewed = $this->freshRequest()->post('/auth/oauth/agents/token', [
            'client_id' => $id, 'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'],
        ], $form)->assertOk()->json('access_token');
        $tools($renewed)->assertOk();
        $this->assertGuest('web');
    }
}
