<?php

namespace App\Mcp;

use App\Models\User;
use App\Services\Auth\AgeEligibility;
use App\Services\Auth\SignIn;
use App\Support\InstanceFeatures;
use BWH\Auth\OAuth\Api\ApiKeySet;
use BWH\Auth\OAuth\Api\ApiKeysUnavailable;
use BWH\Auth\OAuth\Api\ApiTokenVerifier;
use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use BWH\Auth\OAuth\Session\ProviderIdentityEnforcement;
use BWH\Auth\OAuth\Session\ProviderIdentityPolicy;
use BWH\Auth\OAuth\Session\ProviderSessionExpired;
use BWH\Auth\OAuth\Session\ProviderStatusUnavailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Shared account and review checks for the manual bearer and provider access tokens. */
final class UploadConnection
{
    public function __construct(private AgeEligibility $age, private ProviderIdentityPolicy $provider, private ProviderIdentityEnforcement $enforcement) {}

    public function eligible(User $user): bool
    {
        return ! $user->trashed() && $user->isActive() && ! $user->isBanned() && $user->isApproved()
            && $user->hasVerifiedEmail() && $this->age->reason($user) === null
            && $user->oauth_provider === SignIn::provider() && filled($user->oauth_subject);
    }

    private function binding(User $user): string
    {
        return hash('sha256', serialize([$user->oauth_provider, $user->oauth_subject, $user->getAuthPassword(), $this->enforcement->enabled()]));
    }

    public function connect(User $user, bool $adminPhotos = false, bool $invitations = false): string
    {
        abort_unless($this->eligible($user), 403);
        abort_if($adminPhotos && (! $user->isAdmin() || ! InstanceFeatures::enabled('events')), 403);
        abort_if($invitations && $adminPhotos, 422);
        $token = $user->id.'.'.Str::random(64);
        try {
            $status = $this->enforcement->enabled() ? $this->provider->current((string) $user->oauth_subject) : null;
        } catch (ProviderSessionExpired) {
            abort(403);
        } catch (ProviderStatusUnavailable) {
            abort(503);
        }
        Cache::put("upload-agent:{$user->id}", [
            'invitations' => $invitations,
            'invitation_admin' => $invitations && $user->isAdmin(),
            'admin_photos' => $adminPhotos, 'digest' => hash('sha256', $token), 'binding' => $this->binding($user), 'status' => $status,
        ], now()->addMinutes(30));

        return $token;
    }

    public function disconnect(User $user): void
    {
        Cache::forget("upload-agent:{$user->id}");
    }

    public function digest(User $user): ?string
    {
        $grant = Cache::get("upload-agent:{$user->id}");

        return $grant !== null && $grant['binding'] === $this->binding($user) ? $grant['digest'] : null;
    }

    private function oauthBinding(User $user): string
    {
        return hash('sha256', serialize([$this->binding($user), OAuthResourceIndicator::issuer(), OAuthResourceIndicator::resource()]));
    }

    public function active(User $user, string $id): bool
    {
        if (! str_starts_with($id, 'oauth:')) {
            return $this->digest($user) === $id;
        }

        return config('bherila-auth.upload_agent.enabled') && $this->eligible($user)
            && Cache::get("upload-agent:{$user->id}:{$id}") === $this->oauthBinding($user);
    }

    /** A change of role invalidates both proposals and access to administrator history. */
    public function invitationGrant(User $user): ?string
    {
        $grant = Cache::get("upload-agent:{$user->id}");
        if (($grant['invitations'] ?? false) !== true || ! $this->eligible($user)
            || $grant['invitation_admin'] !== $user->isAdmin() || $grant['binding'] !== $this->binding($user)) {
            return null;
        }

        return $grant['digest'];
    }

    public function adminPhotos(User $user, ?string $id): bool
    {
        if (! $id || str_starts_with($id, 'oauth:') || ! $this->eligible($user) || ! $user->isAdmin()
            || ! InstanceFeatures::enabled('events')) {
            return false;
        }
        $grant = Cache::get("upload-agent:{$user->id}");

        return ($grant['admin_photos'] ?? false) === true && $grant['digest'] === $id
            && $grant['binding'] === $this->binding($user);
    }

    public function reviewGrant(User $user): ?string
    {
        $id = request()->attributes->get('upload_agent_grant');

        return is_string($id) && $this->active($user, $id) ? $id : null;
    }

    public function reviewExpiry(): Carbon
    {
        $deadline = request()->attributes->get('upload_agent_expiry');

        return $deadline ? now()->addMinutes(10)->min($deadline) : now()->addMinutes(10);
    }

    /** @return array{User, string} */
    public function authenticate(#[\SensitiveParameter] ?string $token, bool $allowOAuth = true, bool $code = false): array
    {
        if ($allowOAuth && config('bherila-auth.upload_agent.enabled') && is_string($token) && substr_count($token, '.') === 2) {
            return $this->oauth($token);
        }

        abort_unless(is_string($token) && preg_match('/\A([1-9][0-9]{0,17})\.[A-Za-z0-9]{64}\z/', $token, $parts), 401);
        $grant = Cache::get("upload-agent:{$parts[1]}");
        abort_unless($grant !== null && hash_equals($grant['digest'], hash('sha256', $token)), 401);
        abort_if(! $code && ($grant['invitations'] ?? false), 401);
        $user = User::find($parts[1]);
        abort_unless($user instanceof User && $this->eligible($user) && $grant['binding'] === $this->binding($user), 401);
        abort_if(($grant['invitations'] ?? false) && $this->invitationGrant($user) !== $grant['digest'], 401);
        request()->attributes->set('invitation_only', ($grant['invitations'] ?? false) === true);
        if (! $this->verified($user, $grant['status'])) {
            $this->disconnect($user);
            abort(401);
        }

        return [$user, $grant['digest']];
    }

    /** @return array{User, string} */
    private function oauth(#[\SensitiveParameter] string $token): array
    {
        $issuer = OAuthResourceIndicator::issuer();
        $resource = OAuthResourceIndicator::resource();
        $scopes = config('bherila-auth.oauth_server.scopes');
        try {
            $keys = new ApiKeySet($issuer, config('bherila-auth.upload_agent.public_keys'), config('bherila-auth.upload_agent.revoked'));
            $claims = (new ApiTokenVerifier($keys))->verify($token, $resource, $scopes, $scopes);
        } catch (ApiKeysUnavailable) {
            abort(503, '', ['Retry-After' => '60']);
        }
        abort_unless($claims && Str::isUuid($claims['grant_id'] ?? null)
            && is_int($claims['recovery_epoch'] ?? null) && $claims['recovery_epoch'] > 0, 401);
        $user = User::where('oauth_provider', SignIn::provider())->where('oauth_subject', $claims['sub'])->first();
        abort_unless($user && $this->eligible($user) && $user->oauth_subject === $claims['sub'], 401);
        $id = 'oauth:'.hash('sha256', serialize([$claims['client_id'], $claims['grant_id'], $claims['jti']]));
        $cache = "upload-agent:{$user->id}:{$id}";
        if (! $this->verified($user, ['generation' => $claims['credential_version'], 'epoch' => $claims['recovery_epoch']])) {
            Cache::forget($cache);
            abort(401);
        }

        // A review may never outlive the signed credential which created it.
        $expiry = now()->setTimestamp($claims['exp']);
        request()->attributes->set('upload_agent_expiry', $expiry);
        Cache::put($cache, $this->oauthBinding($user), $expiry);

        return [$user, $id];
    }

    private function verified(User $user, ?array $status): bool
    {
        if ($this->enforcement->enabled()) {
            try {
                $this->provider->verify((string) $user->oauth_subject, $status['generation'], epoch: $status['epoch']);
            } catch (ProviderSessionExpired) {
                return false;
            } catch (ProviderStatusUnavailable) {
                abort(503);
            }
        }

        return true;
    }
}
