<?php

namespace App\Services;

use App\Exceptions\InvalidMfaLifecycleFactorException;
use App\Models\User;
use App\Support\Identity\MfaPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class MfaLifecycleService
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly IdentitySessionService $sessions,
        private readonly MfaPolicy $policy,
    ) {}

    /** @return array<int, string> */
    public function regenerateRecoveryCodes(
        User $user,
        string $method,
        string $code,
        ?string $currentSessionId,
    ): array {
        return DB::transaction(function () use ($user, $method, $code, $currentSessionId): array {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $this->ensureEligible($lockedUser);
            $this->verifyFactor($lockedUser, $method, $code);

            $recoveryCodes = $this->mfa->replaceRecoveryCodes($lockedUser);
            $revokedSessions = $this->sessions->revokeOtherSessions($lockedUser, $currentSessionId);
            $this->sessions->rotateRememberToken($lockedUser);

            $auditLog = AuditLogger::log(
                'identity.mfa_recovery_codes_regenerated',
                'identity',
                $lockedUser,
                [],
                [
                    'result' => 'regenerated',
                    'sessions_revoked' => $revokedSessions,
                    'recovery_codes_count' => count($recoveryCodes),
                ],
            );

            if ($auditLog === null) {
                throw new RuntimeException('No se pudo registrar la regeneración de códigos MFA.');
            }

            return $recoveryCodes;
        });
    }

    public function reset(
        User $user,
        string $method,
        string $code,
        ?string $currentSessionId,
    ): bool {
        return DB::transaction(function () use ($user, $method, $code, $currentSessionId): bool {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $this->ensureEligible($lockedUser);
            $this->verifyFactor($lockedUser, $method, $code);
            $mfaRequiredAfterReset = $this->policy->requiresMfa($lockedUser);

            $lockedUser->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            $revokedSessions = $this->sessions->revokeOtherSessions($lockedUser, $currentSessionId);
            $this->sessions->rotateRememberToken($lockedUser);

            $auditLog = AuditLogger::log('identity.mfa_reset', 'identity', $lockedUser, [], [
                'result' => 'reset',
                'sessions_revoked' => $revokedSessions,
                'mfa_required_after_reset' => $mfaRequiredAfterReset,
            ]);

            if ($auditLog === null) {
                throw new RuntimeException('No se pudo registrar el restablecimiento de MFA.');
            }

            return $mfaRequiredAfterReset;
        });
    }

    private function verifyFactor(User $lockedUser, string $method, string $code): void
    {
        $valid = match ($method) {
            'totp' => $this->mfa->verifyTotp((string) $lockedUser->two_factor_secret, $code),
            'recovery' => $this->mfa->consumeRecoveryCode($lockedUser, $code),
            default => false,
        };

        if (! $valid) {
            throw new InvalidMfaLifecycleFactorException;
        }
    }

    private function ensureEligible(User $user): void
    {
        if ($user->status !== 'active' || ! $user->hasMfaEnabled()) {
            throw ValidationException::withMessages([
                'mfa' => 'La autenticación de dos factores no está disponible para esta cuenta.',
            ]);
        }
    }
}
