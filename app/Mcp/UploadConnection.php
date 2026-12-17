<?php

namespace App\Mcp;

use App\Models\User;
use App\Services\Auth\AgeEligibility;
use App\Services\Auth\SignIn;
use BWH\Auth\OAuth\Session\ProviderIdentityEnforcement;
use BWH\Auth\OAuth\Session\ProviderIdentityPolicy;
use BWH\Auth\OAuth\Session\ProviderSessionExpired;
use BWH\Auth\OAuth\Session\ProviderStatusUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** One short-lived, independently revocable metadata and preview grant per owner. */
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

    public function connect(User $user): string
    {
        abort_unless($this->eligible($user), 403);
        $token = $user->id.'.'.Str::random(64);
        try {
            $status = $this->enforcement->enabled() ? $this->provider->current((string) $user->oauth_subject) : null;
        } catch (ProviderSessionExpired) {
            abort(403);
        } catch (ProviderStatusUnavailable) {
            abort(503);
        }
        Cache::put("upload-agent:{$user->id}", [
            'digest' => hash('sha256', $token), 'binding' => $this->binding($user), 'status' => $status,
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

    public function authenticate(?string $token): User
    {
        abort_unless(is_string($token) && preg_match('/\A([1-9][0-9]{0,17})\.[A-Za-z0-9]{64}\z/', $token, $parts), 401);
        $grant = Cache::get("upload-agent:{$parts[1]}");
        abort_unless($grant !== null && hash_equals($grant['digest'], hash('sha256', $token)), 401);
        $user = User::find($parts[1]);
        abort_unless($user instanceof User && $this->eligible($user) && $grant['binding'] === $this->binding($user), 401);
        if ($this->enforcement->enabled()) {
            try {
                $this->provider->verify((string) $user->oauth_subject, $grant['status']['generation'], epoch: $grant['status']['epoch']);
            } catch (ProviderSessionExpired) {
                $this->disconnect($user);
                abort(401);
            } catch (ProviderStatusUnavailable) {
                abort(503);
            }
        }

        return $user;
    }
}
