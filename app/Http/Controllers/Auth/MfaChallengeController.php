<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\MfaRecoveryChallengeRequest;
use App\Http\Requests\Auth\MfaTotpChallengeRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\MfaLoginChallengeService;
use App\Services\MfaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class MfaChallengeController extends Controller
{
    public function show(Request $request, MfaLoginChallengeService $challenges): RedirectResponse|View
    {
        if (! $challenges->isValid($request)) {
            return $this->invalidChallenge();
        }

        return view('auth.mfa-challenge');
    }

    public function totp(
        MfaTotpChallengeRequest $request,
        MfaLoginChallengeService $challenges,
        MfaService $mfa,
    ): RedirectResponse {
        $user = $challenges->currentUser($request);

        if (! $user) {
            return $this->invalidChallenge();
        }

        if (! $mfa->verifyTotp((string) $user->two_factor_secret, $request->validated('code'))) {
            $this->auditFailure($user, 'totp');

            return back()->withErrors([
                'code' => 'No pudimos verificar el codigo. Intentalo nuevamente.',
            ]);
        }

        return $this->complete($request, $challenges, 'totp');
    }

    public function recovery(
        MfaRecoveryChallengeRequest $request,
        MfaLoginChallengeService $challenges,
        MfaService $mfa,
    ): RedirectResponse {
        $user = $challenges->currentUser($request);

        if (! $user) {
            return $this->invalidChallenge();
        }

        if (! $mfa->consumeRecoveryCode($user, $request->validated('code'))) {
            $this->auditFailure($user, 'recovery');

            return back()->withErrors([
                'code' => 'No pudimos verificar el codigo. Intentalo nuevamente.',
            ]);
        }

        return $this->complete($request, $challenges, 'recovery');
    }

    public function cancel(Request $request, MfaLoginChallengeService $challenges): RedirectResponse
    {
        $user = $challenges->currentUser($request);

        if ($user) {
            AuditLogger::log('identity.mfa_challenge_cancelled', 'identity', $user, [], [
                'result' => 'cancelled',
            ]);
        }

        $challenges->clear($request);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function complete(
        Request $request,
        MfaLoginChallengeService $challenges,
        string $method,
    ): RedirectResponse {
        $user = $challenges->complete($request, $method);

        if (! $user) {
            return $this->invalidChallenge();
        }

        return redirect()->intended($this->destination($user));
    }

    private function invalidChallenge(): RedirectResponse
    {
        return redirect()->route('login')->with(
            'status',
            'La verificacion en dos pasos ya no es valida. Inicia sesion nuevamente.',
        );
    }

    private function auditFailure(User $user, string $method): void
    {
        AuditLogger::log('identity.mfa_challenge_failed', 'identity', $user, [], [
            'method' => $method,
            'result' => 'invalid_code',
        ]);
    }

    private function destination(User $user): string
    {
        return $user->hasRole('super_admin', 'web')
            ? route('profile.edit', absolute: false)
            : route('dashboard', absolute: false);
    }
}
