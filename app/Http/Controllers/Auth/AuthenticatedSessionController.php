<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\AuditLogger;
use App\Services\ClinicAccessResolver;
use App\Services\MfaLoginChallengeService;
use App\Support\Identity\MfaPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(
        LoginRequest $request,
        ClinicAccessResolver $clinicAccessResolver,
        MfaPolicy $mfaPolicy,
        MfaLoginChallengeService $challenges,
    ): RedirectResponse {
        $user = $request->authenticateCredentials();
        $challenges->clear($request);

        $isSuperAdmin = $user->hasRole('super_admin', 'web');

        if (! $isSuperAdmin && ! $clinicAccessResolver->resolve($user)) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()
                ->route('login')
                ->withErrors([
                    'email' => "Tu usuario no tiene acceso activo a una cl\u{00ED}nica. Contacta al administrador.",
                ])
                ->withInput($request->only('email'));
        }

        if ($mfaPolicy->requiresMfa($user)) {
            if ($user->hasMfaEnabled()) {
                $request->session()->regenerate();
                $challenges->begin($request, $user, $request->boolean('remember'));

                return redirect()->route('mfa.challenge.show');
            }

            Auth::guard('web')->login($user, false);
            $request->session()->regenerate();
            $request->session()->put([
                'auth.password_confirmed_at' => now()->timestamp,
                'identity.mfa_enrollment_required' => true,
            ]);
            AuditLogger::log('identity.mfa_enrollment_required', 'identity', $user, [], [
                'result' => 'required',
            ]);

            return redirect()->intended(
                route('profile.mfa.show', absolute: false),
            );
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        AuditLogger::log('identity.login_succeeded', 'identity', $user);

        return redirect()->intended(
            $isSuperAdmin
                ? route('profile.edit', absolute: false)
                : route('dashboard', absolute: false),
        );
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        AuditLogger::log('identity.logout', 'identity', $user);
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
