<?php

namespace App\Services;

use App\Models\User;
use App\Support\Identity\EmailNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RobThree\Auth\Algorithm;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;

final class MfaService
{
    public function startEnrollment(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());

            $this->ensureActive($lockedUser);

            if ($lockedUser->hasMfaEnabled()) {
                throw ValidationException::withMessages([
                    'mfa' => 'La autenticación de dos factores ya está activada.',
                ]);
            }

            $lockedUser->forceFill([
                'two_factor_secret' => $this->engine()->createSecret(),
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            AuditLogger::log('identity.mfa_enrollment_started', 'identity', $lockedUser, [], [
                'result' => 'started',
            ]);
        });
    }

    public function provisioningUri(User $user): string
    {
        $secret = $this->pendingSecret($user);

        return $this->engine()->getQRText(EmailNormalizer::normalize($user->email), $secret);
    }

    public function qrCodeDataUri(User $user, int $size = 240): string
    {
        $secret = $this->pendingSecret($user);

        return $this->engine()->getQRCodeImageAsDataUri(
            EmailNormalizer::normalize($user->email),
            $secret,
            $size,
        );
    }

    public function verifyTotp(string $secret, string $code): bool
    {
        return $this->engine()->verifyCode(
            $secret,
            $code,
            max(0, min(1, (int) config('identity.mfa.window', 1))),
        );
    }

    /** @return array<int, string> */
    public function confirmEnrollment(User $user, string $code): array
    {
        return DB::transaction(function () use ($user, $code): array {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());

            $this->ensureActive($lockedUser);

            if (! $lockedUser->hasPendingMfaEnrollment()) {
                throw ValidationException::withMessages([
                    'mfa' => 'No existe una configuración de dos factores pendiente.',
                ]);
            }

            if (! $this->verifyTotp((string) $lockedUser->two_factor_secret, $code)) {
                throw ValidationException::withMessages([
                    'code' => 'El código de autenticación no es válido.',
                ]);
            }

            $plainTextCodes = $this->replaceRecoveryCodes($lockedUser);
            $lockedUser->forceFill(['two_factor_confirmed_at' => now()])->save();

            return $plainTextCodes;
        });
    }

    /** @return array<int, string> */
    public function replaceRecoveryCodes(User $user): array
    {
        $plainTextCodes = $this->generateRecoveryCodes();
        $user->forceFill([
            'two_factor_recovery_codes' => array_map(
                static fn (string $recoveryCode): string => Hash::make($recoveryCode),
                $plainTextCodes,
            ),
        ])->save();

        return $plainTextCodes;
    }

    public function consumeRecoveryCode(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if (! $lockedUser->hasMfaEnabled()) {
                return false;
            }

            $recoveryCodes = $lockedUser->two_factor_recovery_codes ?? [];
            $normalizedCode = strtoupper(trim($code));

            foreach ($recoveryCodes as $index => $hash) {
                if (! is_string($hash) || ! Hash::check($normalizedCode, $hash)) {
                    continue;
                }

                unset($recoveryCodes[$index]);
                $lockedUser->forceFill([
                    'two_factor_recovery_codes' => array_values($recoveryCodes),
                ])->save();

                return true;
            }

            return false;
        });
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    private function pendingSecret(User $user): string
    {
        $user->refresh();

        if (! $user->hasPendingMfaEnrollment()) {
            throw ValidationException::withMessages([
                'mfa' => 'No existe una configuración de dos factores pendiente.',
            ]);
        }

        return (string) $user->two_factor_secret;
    }

    /** @return array<int, string> */
    private function generateRecoveryCodes(): array
    {
        $count = max(1, (int) config('identity.mfa.recovery_codes', 8));

        return array_map(
            static fn (): string => implode('-', str_split(strtoupper(bin2hex(random_bytes(10))), 5)),
            range(1, $count),
        );
    }

    private function ensureActive(User $user): void
    {
        if ($user->status !== 'active') {
            throw ValidationException::withMessages([
                'mfa' => 'La cuenta debe estar activa para configurar la autenticación de dos factores.',
            ]);
        }
    }

    private function engine(): TwoFactorAuth
    {
        return new TwoFactorAuth(
            qrcodeprovider: new BaconQrCodeProvider(
                borderWidth: 3,
                backgroundColour: '#ffffff',
                foregroundColour: '#0f172a',
                format: 'svg',
            ),
            issuer: (string) config('identity.mfa.issuer', 'MediFlow'),
            digits: (int) config('identity.mfa.digits', 6),
            period: (int) config('identity.mfa.period', 30),
            algorithm: Algorithm::Sha1,
        );
    }
}
