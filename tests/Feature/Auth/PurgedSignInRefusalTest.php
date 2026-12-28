<?php

namespace Tests\Feature\Auth;

use App\Models\RefusedSignIn;
use App\Models\User;
use App\Services\Auth\ProviderIdentityDeletion;
use BWH\Auth\OAuth\Lifecycle\IdentityMerge;
use BWH\Auth\OAuth\Lifecycle\IdentityTombstone;
use BWH\Auth\OAuth\Lifecycle\MergedIdentities;
use BWH\Auth\OAuth\Login\AccountNotProvisioned;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * An admin purge refuses the provider identity, so the person cannot sign
 * straight back in to a fresh, approved account; an administrator lifts it.
 */
class PurgedSignInRefusalTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_URL = 'https://id.example.test';

    /** @var array<string, mixed> */
    protected array $identity = ['email_verified' => true, 'sub' => '42', 'name' => 'Avery Example', 'email' => 'avery@example.test', 'credential_version' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'auth.sign_in' => 'provider',
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => self::PROVIDER_URL,
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
        Http::fake([
            self::PROVIDER_URL.'/oauth/token' => fn () => Http::response(['access_token' => 'access-1', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::PROVIDER_URL.'/api/oauth/user' => fn () => Http::response($this->identity),
        ]);
        User::factory()->admin()->create(['id' => 1]);
    }

    /** A fresh browser runs the provider round trip and returns the callback response. */
    private function signIn(bool $json = false): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultHeaders = [];
        $location = (string) $this->get('/login')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $this->withHeaders($json ? ['Accept' => 'application/json'] : [])
            ->get('/oauth/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
    }

    private function boundAccount(string $subject = '42', string $email = 'avery@example.test'): User
    {
        return User::factory()->approved()->create(['email' => $email, 'oauth_provider' => 'example', 'oauth_subject' => $subject]);
    }

    private function purge(User $admin, User $target): void
    {
        $this->actingAs($admin)->deleteJson("/api/admin/users/{$target->id}")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $target->id]);
    }

    public function test_a_failed_final_delete_rolls_back_the_refusal(): void
    {
        $admin = User::factory()->admin()->create();
        $target = $this->boundAccount();
        User::forceDeleting(function (User $user) use ($target): void {
            if ($user->is($target)) {
                abort(409);
            }
        });

        $this->actingAs($admin)->deleteJson("/api/admin/users/{$target->id}")->assertConflict();
        $this->assertDatabaseHas('users', ['id' => $target->id, 'is_disabled' => true]);
        $this->assertDatabaseCount('refused_sign_ins', 0);
    }

    public function test_an_admin_purge_refuses_sign_in_for_the_same_subject(): void
    {
        $admin = User::factory()->admin()->create();
        $target = $this->boundAccount();
        $this->purge($admin, $target);

        $refusal = RefusedSignIn::query()->sole();
        $this->assertSame(['example', '42', $target->id, $admin->id],
            [$refusal->oauth_provider, $refusal->oauth_subject, $refusal->purged_user_id, $refusal->refused_by_user_id]);
        // Provider and subject only: nothing that names the person is kept.
        $this->assertSame(['id', 'oauth_provider', 'oauth_subject', 'purged_user_id', 'refused_by_user_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('refused_sign_ins'));

        $users = User::withTrashed()->count();
        $this->signIn(json: true)->assertForbidden()
            ->assertJson(['message' => 'An administrator removed your account here. Ask an administrator to allow you to sign in again.']);
        $this->assertGuest();
        $this->assertSame($users, User::withTrashed()->count());
        $this->assertDatabaseMissing('users', ['oauth_subject' => '42']);

        // A browser goes back to the provider's applications page, as other refusals do.
        $this->signIn()->assertRedirect(self::PROVIDER_URL.'/applications?access_denied=1');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['oauth_subject' => '42']);
    }

    public function test_lifting_the_refusal_lets_the_subject_sign_in_to_a_new_account(): void
    {
        $admin = User::factory()->admin()->create();
        $this->purge($admin, $this->boundAccount());
        $refusal = RefusedSignIn::query()->sole();

        $this->actingAs($admin)->getJson('/api/admin/refused-sign-ins')->assertOk()
            ->assertJsonPath('data.0.id', $refusal->id)
            ->assertJsonPath('data.0.subject', '42')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonMissingPath('data.0.email');
        $this->actingAs($admin)->deleteJson("/api/admin/refused-sign-ins/{$refusal->id}")->assertOk();
        $this->assertDatabaseMissing('refused_sign_ins', ['id' => $refusal->id]);

        $this->signIn()->assertRedirect();
        $account = User::query()->where('oauth_provider', 'example')->where('oauth_subject', '42')->sole();
        $this->assertAuthenticatedAs($account);
        $this->assertNotNull($account->approved_at);
        $this->assertFalse($account->is_admin);
    }

    public function test_only_admins_list_or_lift_refusals(): void
    {
        $member = $this->boundAccount('member-subject', 'member@example.test');
        $refusal = RefusedSignIn::query()->create(['oauth_provider' => 'example', 'oauth_subject' => '42']);

        $this->actingAs($member)->getJson('/api/admin/refused-sign-ins')->assertForbidden();
        $this->actingAs($member)->deleteJson("/api/admin/refused-sign-ins/{$refusal->id}")->assertForbidden();
        $this->assertDatabaseHas('refused_sign_ins', ['id' => $refusal->id]);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/admin/refused-sign-ins?page=0')->assertUnprocessable();
    }

    public function test_a_purge_leaves_other_subjects_free_to_sign_up(): void
    {
        $this->purge(User::factory()->admin()->create(), $this->boundAccount());

        $this->identity = ['sub' => '43', 'email' => 'blake@example.test', 'name' => 'Blake Example'] + $this->identity;
        $this->signIn()->assertRedirect();
        $this->assertAuthenticatedAs(User::query()->where('oauth_subject', '43')->sole());
        $this->assertSame(1, RefusedSignIn::query()->count());
    }

    public function test_a_purged_identity_merged_into_another_is_still_refused(): void
    {
        $this->purge(User::factory()->admin()->create(), $this->boundAccount());

        $this->identity = ['sub' => '43', 'email' => 'avery.new@example.test', 'former_subjects' => ['41', '42']] + $this->identity;
        $this->signIn(json: true)->assertForbidden()
            ->assertJsonPath('message', 'An administrator removed your account here. Ask an administrator to allow you to sign in again.');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['oauth_subject' => '43']);
    }

    public function test_a_merge_does_not_move_another_account_onto_a_purged_identity(): void
    {
        $this->purge(User::factory()->admin()->create(), $this->boundAccount('43', 'avery.new@example.test'));
        $other = $this->boundAccount();
        $this->identity = ['sub' => '43', 'email' => 'avery.new@example.test', 'former_subjects' => ['42']] + $this->identity;

        $this->signIn(json: true)->assertForbidden();
        $this->assertGuest();
        try {
            app(MergedIdentities::class)->apply(new IdentityMerge('merge-1', 'example', '42', '43', new DateTimeImmutable));
            $this->fail('The scheduled job moved the account.');
        } catch (AccountNotProvisioned) {
        }
        $this->assertSame('42', $other->fresh()->oauth_subject);

        RefusedSignIn::query()->sole()->delete();
        $this->signIn();
        $this->assertAuthenticatedAs($other);
        $this->assertSame('43', $other->fresh()->oauth_subject);
    }

    public function test_the_same_subject_at_another_provider_is_not_refused(): void
    {
        RefusedSignIn::query()->create(['oauth_provider' => 'another-provider', 'oauth_subject' => '42']);

        $this->signIn()->assertRedirect();
        $this->assertAuthenticatedAs(User::query()->where('oauth_provider', 'example')->where('oauth_subject', '42')->sole());
    }

    public function test_self_deletion_and_provider_deletion_record_no_refusal(): void
    {
        $self = $this->boundAccount();
        $this->actingAs($self)->postJson('/api/account/delete')->assertOk();
        $this->assertSoftDeleted($self);

        $atProvider = $this->boundAccount('44', 'casey@example.test');
        app(ProviderIdentityDeletion::class)->handle(new IdentityTombstone('tombstone-1', 'example', '44', new DateTimeImmutable, new DateTimeImmutable('+30 days'), null));
        $this->assertSoftDeleted($atProvider);

        $this->assertSame(0, RefusedSignIn::query()->count());

        // The deleted account still holds its subject: the person meets the
        // deleted-account answer, not the purge refusal, and can be restored.
        $this->signIn(json: true)->assertForbidden()->assertJson(['message' => 'This account has been deleted.']);
        $self->restore();
        $this->signIn()->assertRedirect();
        $this->assertAuthenticatedAs($self->fresh());
    }

    public function test_purging_an_account_never_bound_to_the_provider_refuses_nothing(): void
    {
        $this->purge(User::factory()->admin()->create(), User::factory()->approved()->create(['oauth_provider' => null, 'oauth_subject' => null]));

        $this->assertSame(0, RefusedSignIn::query()->count());
    }
}
