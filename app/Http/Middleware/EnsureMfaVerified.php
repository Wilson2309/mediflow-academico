<?php

namespace App\Http\Middleware;

use App\Services\MfaLoginChallengeService;
use App\Support\ControlledResponse;
use App\Support\Identity\MfaPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnsureMfaVerified
{
    private const ALLOWED_ROUTES = [
        'logout',
        'verification.notice',
        'verification.verify',
        'verification.send',
        'password.confirm',
        'password.confirm.store',
        'profile.mfa.show',
        'profile.mfa.setup',
        'profile.mfa.confirm',
        'mfa.challenge.show',
        'mfa.challenge.totp',
        'mfa.challenge.recovery',
        'mfa.challenge.cancel',
    ];

    public function __construct(
        private readonly MfaPolicy $policy,
        private readonly MfaLoginChallengeService $challenges,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $this->policy->requiresMfa($user)) {
            return $next($request);
        }

        if (! $user->hasMfaEnabled()) {
            $request->session()->put('identity.mfa_enrollment_required', true);

            if ($this->isAllowed($request)) {
                return $next($request);
            }

            if ($request->expectsJson()) {
                return ControlledResponse::jsonError(403, 'MFA_REQUIRED');
            }

            return redirect()->route('profile.mfa.show');
        }

        $request->session()->forget('identity.mfa_enrollment_required');

        if ($this->hasValidMarker($request, (int) $user->getKey()) || $this->isAllowed($request)) {
            return $next($request);
        }

        $remember = Auth::guard('web')->viaRemember();

        if (! $request->expectsJson() && $request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        Auth::guard('web')->logout();
        $request->session()->regenerate();
        $user->refresh();
        $this->challenges->begin($request, $user, $remember);

        if ($request->expectsJson()) {
            return ControlledResponse::jsonError(403, 'MFA_REQUIRED');
        }

        return redirect()->route('mfa.challenge.show');
    }

    private function isAllowed(Request $request): bool
    {
        return in_array($request->route()?->getName(), self::ALLOWED_ROUTES, true);
    }

    private function hasValidMarker(Request $request, int $userId): bool
    {
        $verifiedUserId = $request->session()->get('identity.mfa_verified_user_id');
        $verifiedAt = $request->session()->get('identity.mfa_verified_at');

        return is_int($verifiedUserId)
            && $verifiedUserId === $userId
            && is_int($verifiedAt)
            && $verifiedAt > 0
            && $verifiedAt <= now()->timestamp;
    }
}
