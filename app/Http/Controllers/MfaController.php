<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidMfaLifecycleFactorException;
use App\Http\Requests\ConfirmMfaEnrollmentRequest;
use App\Http\Requests\MfaLifecycleRequest;
use App\Services\AuditLogger;
use App\Services\IdentitySessionService;
use App\Services\MfaLifecycleService;
use App\Services\MfaLoginChallengeService;
use App\Services\MfaService;
use App\Support\Identity\MfaPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;

final class MfaController extends Controller
{
    public function show(Request $request, MfaService $mfa, MfaPolicy $policy): View
    {
        $user = $request->user();
        $pending = $user->hasPendingMfaEnrollment();

        return view('profile.mfa.show', [
            'user' => $user,
            'pending' => $pending,
            'enabled' => $user->hasMfaEnabled(),
            'secret' => $pending ? (string) $user->two_factor_secret : null,
            'mfaRequired' => $policy->requiresMfa($user),
            'qrCode' => $pending ? $mfa->qrCodeDataUri($user) : null,
        ]);
    }

    public function setup(Request $request, MfaService $mfa): RedirectResponse
    {
        $mfa->startEnrollment($request->user());

        return redirect()->route('profile.mfa.show');
    }

    public function confirm(
        ConfirmMfaEnrollmentRequest $request,
        MfaService $mfa,
        IdentitySessionService $sessions,
    ): View {
        $enrollmentRequired = $request->session()->get('identity.mfa_enrollment_required') === true;
        $user = $request->user();
        $currentSessionId = $request->session()->getId();
        $recoveryCodes = DB::transaction(function () use ($mfa, $request, $sessions, $user, $currentSessionId): array {
            $recoveryCodes = $mfa->confirmEnrollment($user, $request->validated('code'));
            $revokedSessions = $sessions->revokeOtherSessions($user, $currentSessionId);
            $sessions->rotateRememberToken($user);

            $user->refresh();
            $auditLog = AuditLogger::log('identity.mfa_enabled', 'identity', $user, [], [
                'sessions_revoked' => $revokedSessions,
                'recovery_codes_count' => count($recoveryCodes),
                'result' => 'enabled',
            ]);

            if ($auditLog === null) {
                throw new RuntimeException('No se pudo registrar la activacion de MFA.');
            }

            return $recoveryCodes;
        });

        $request->session()->regenerate();
        $request->session()->put([
            'identity.mfa_verified_user_id' => (int) $user->getKey(),
            'identity.mfa_verified_at' => now()->timestamp,
        ]);
        $request->session()->forget('identity.mfa_enrollment_required');

        $user->refresh();
        if ($enrollmentRequired) {
            AuditLogger::log('identity.login_succeeded', 'identity', $user);
        }

        return view('profile.mfa.recovery-codes', [
            'user' => $user,
            'recoveryCodes' => $recoveryCodes,
            'continueAction' => [
                'url' => $user->hasRole('super_admin', 'web')
                    ? route('profile.edit', absolute: false)
                    : route('dashboard', absolute: false),
            ],
        ]);
    }

    public function regenerateRecoveryCodes(
        MfaLifecycleRequest $request,
        MfaLifecycleService $lifecycle,
        MfaLoginChallengeService $challenges,
    ): RedirectResponse|View {
        $user = $request->user();

        try {
            $recoveryCodes = $lifecycle->regenerateRecoveryCodes(
                $user,
                $request->validated('method'),
                $request->validated('code'),
                $request->session()->getId(),
            );
        } catch (InvalidMfaLifecycleFactorException) {
            return back()->withErrors([
                'code' => 'No pudimos verificar el factor de seguridad.',
            ]);
        }

        $request->session()->regenerate();
        $challenges->clear($request);
        $request->session()->put([
            'identity.mfa_verified_user_id' => (int) $user->getKey(),
            'identity.mfa_verified_at' => now()->timestamp,
        ]);
        $user->refresh();

        return view('profile.mfa.recovery-codes', [
            'user' => $user,
            'recoveryCodes' => $recoveryCodes,
            'regenerated' => true,
            'continueAction' => [
                'url' => route('profile.mfa.show', absolute: false),
            ],
        ]);
    }

    public function reset(
        MfaLifecycleRequest $request,
        MfaLifecycleService $lifecycle,
        MfaLoginChallengeService $challenges,
    ): RedirectResponse {
        $user = $request->user();

        try {
            $mfaRequired = $lifecycle->reset(
                $user,
                $request->validated('method'),
                $request->validated('code'),
                $request->session()->getId(),
            );
        } catch (InvalidMfaLifecycleFactorException) {
            return back()->withErrors([
                'code' => 'No pudimos verificar el factor de seguridad.',
            ]);
        }

        $user->refresh();
        $request->session()->regenerate();
        $challenges->clear($request);
        $request->session()->forget([
            'identity.mfa_verified_user_id',
            'identity.mfa_verified_at',
            'identity.mfa_enrollment_required',
        ]);

        if ($mfaRequired) {
            $request->session()->put([
                'identity.mfa_enrollment_required' => true,
                'auth.password_confirmed_at' => now()->timestamp,
            ]);

            return redirect()->route('profile.mfa.show')
                ->with('status', 'Debes configurar nuevamente la autenticación de dos factores.');
        }

        return redirect()->route('profile.edit')
            ->with('status', 'La autenticación de dos factores fue restablecida.');
    }
}
