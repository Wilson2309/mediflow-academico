<?php

namespace App\Services;

use App\Models\User;
use App\Support\Identity\MfaPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class MfaLoginChallengeService
{
    private const USER_ID = 'identity.mfa_login.user_id';

    private const REMEMBER = 'identity.mfa_login.remember';

    private const STARTED_AT = 'identity.mfa_login.started_at';

    private const AUTH_STAMP = 'identity.mfa_login.auth_stamp';

    private const CONTEXT_KEYS = [
        self::USER_ID,
        self::REMEMBER,
        self::STARTED_AT,
        self::AUTH_STAMP,
    ];

    public function __construct(
        private readonly MfaPolicy $policy,
        private readonly ClinicAccessResolver $clinicAccessResolver,
    ) {}

    public function begin(Request $request, User $user, bool $remember): void
    {
        $this->clear($request);
        $request->session()->put([
            self::USER_ID => (int) $user->getKey(),
            self::REMEMBER => $remember,
            self::STARTED_AT => now()->timestamp,
            self::AUTH_STAMP => $this->authStamp($user),
        ]);

        AuditLogger::log('identity.mfa_challenge_started', 'identity', $user, [], [
            'result' => 'started',
        ]);
    }

    public function currentUser(Request $request): ?User
    {
        $userId = $request->session()->get(self::USER_ID);
        $remember = $request->session()->get(self::REMEMBER);
        $startedAt = $request->session()->get(self::STARTED_AT);
        $authStamp = $request->session()->get(self::AUTH_STAMP);

        if (! is_int($userId)
            || ! is_bool($remember)
            || ! is_int($startedAt)
            || ! is_string($authStamp)
            || $startedAt > now()->timestamp
            || now()->timestamp - $startedAt > $this->ttlSeconds()) {
            $this->clear($request);

            return null;
        }

        $user = User::query()->find($userId);

        if (! $user
            || $user->status !== 'active'
            || ! $this->policy->requiresMfa($user)
            || ! $user->hasMfaEnabled()
            || ! hash_equals($authStamp, $this->authStamp($user))
            || (! $user->hasRole('super_admin', 'web') && ! $this->clinicAccessResolver->resolve($user))) {
            $this->clear($request);

            return null;
        }

        return $user;
    }

    public function isValid(Request $request): bool
    {
        return $this->currentUser($request) !== null;
    }

    public function complete(Request $request, string $method): ?User
    {
        $user = $this->currentUser($request);

        if (! $user) {
            return null;
        }

        $remember = $request->session()->get(self::REMEMBER) === true;
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        $this->clear($request);
        $request->session()->put([
            'identity.mfa_verified_user_id' => (int) $user->getKey(),
            'identity.mfa_verified_at' => now()->timestamp,
        ]);

        AuditLogger::log('identity.mfa_challenge_succeeded', 'identity', $user, [], [
            'method' => $method,
            'result' => 'succeeded',
        ]);

        if ($method === 'recovery') {
            AuditLogger::log('identity.mfa_recovery_code_used', 'identity', $user, [], [
                'result' => 'consumed',
            ]);
        }

        AuditLogger::log('identity.login_succeeded', 'identity', $user);

        return $user;
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(self::CONTEXT_KEYS);
    }

    private function authStamp(User $user): string
    {
        return hash('sha256', (string) $user->getRememberToken());
    }

    private function ttlSeconds(): int
    {
        return max(1, (int) config('identity.mfa.login_challenge_minutes', 10)) * 60;
    }
}
