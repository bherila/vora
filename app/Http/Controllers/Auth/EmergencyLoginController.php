<?php

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Auth\EmergencyAccess;
use BWH\Auth\Concerns\ThrottlesLoginAttempts;
use BWH\Auth\Contracts\AuthAuditLogger;
use BWH\Auth\Services\PasswordCredentials;
use BWH\Auth\Services\TwoFactorService;
use BWH\Auth\Support\PasswordCredentialStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Emergency sign-in for a designated, unbound operator account while the
 * identity provider is unreachable (routes/emergency.php, EmergencySignIn).
 * It is two-step: verify the password, then issue an email code that the
 * package's verify endpoint, under the emergency route names, completes.
 */
final class EmergencyLoginController
{
    use ThrottlesLoginAttempts;

    public function __construct(
        private readonly AuthAuditLogger $audit,
        private readonly TwoFactorService $twoFactor,
        private readonly PasswordCredentials $passwords,
    ) {}

    public function show(): View
    {
        return view('auth.emergency-login');
    }

    public function store(LoginRequest $request): RedirectResponse|JsonResponse
    {
        $email = (string) $request->validated()['email'];

        $throttle = $this->inspectLoginThrottle($request, email: $email);
        if (! $throttle->allowsLogin()) {
            $this->auditLoginBlocked($request, email: $email, state: $throttle);

            throw ValidationException::withMessages([
                'email' => 'Too many login attempts. Please try again in '.$throttle->availableInSeconds().' seconds.',
            ]);
        }

        $result = $this->passwords->verify($request, $request->safe()->only(['email', 'password']));
        $user = $result->user;
        if ($result->status === PasswordCredentialStatus::InvalidCredentials || $user === null) {
            $this->audit->loginFailed($request, $user, $email, 'invalid_credentials');

            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        // Here "disabled" means "not designated for emergency access". Answer as
        // for a wrong password, so this form never confirms that a password is
        // right for an account that may not use it; the audit keeps the reason.
        if ($result->status === PasswordCredentialStatus::AccountDisabled) {
            $this->audit->loginFailed($request, $user, $email, 'account_disabled');

            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        // Credentials valid: issue the email challenge, never with remember-me.
        // startChallenge() stores the pending-user session keys the package's
        // verify endpoint reads; EmergencySignIn binds them to this flow.
        $attempt = $this->twoFactor->startChallenge($user, $request, false);
        if ($user instanceof User) {
            $request->session()->forget(EmergencyAccess::SESSION);
            $request->session()->put(EmergencyAccess::PENDING, [...app(EmergencyAccess::class)->proof($user), 'token' => $attempt->token]);
        }

        if ($request->expectsJson()) {
            return response()->json(['requires_2fa' => true, 'attempt_token' => $attempt->token]);
        }

        return redirect()->route('emergency.challenge', ['token' => $attempt->token]);
    }

    public function twoFactor(string $token): View
    {
        return view('auth.emergency-login', ['attemptToken' => $token]);
    }
}
