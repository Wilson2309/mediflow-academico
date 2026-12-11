<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class IdentitySessionManagementService
{
    private const REFERENCE_PURPOSE = 'mediflow:identity-session-reference:v1';

    public function __construct(private readonly IdentitySessionService $sessions) {}

    public function isAvailable(): bool
    {
        return $this->sessions->supportsDatabaseSessions()
            && $this->referenceKey() !== null;
    }

    /**
     * @return Collection<int, array{
     *     reference: ?string,
     *     is_current: bool,
     *     browser: string,
     *     platform: string,
     *     masked_ip: string,
     *     last_activity: CarbonImmutable
     * }>
     */
    public function listFor(User $user, string $currentSessionId): Collection
    {
        if (! $this->isAvailable()) {
            return collect();
        }

        $rows = DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->get(['id', 'user_id', 'ip_address', 'user_agent', 'last_activity'])
            ->sort(function (object $left, object $right) use ($currentSessionId): int {
                $leftCurrent = hash_equals($currentSessionId, (string) $left->id);
                $rightCurrent = hash_equals($currentSessionId, (string) $right->id);

                if ($leftCurrent !== $rightCurrent) {
                    return $leftCurrent ? -1 : 1;
                }

                return ((int) $right->last_activity) <=> ((int) $left->last_activity);
            })
            ->values();

        return $rows->map(function (object $row) use ($currentSessionId): array {
            $sessionId = (string) $row->id;
            $isCurrent = hash_equals($currentSessionId, $sessionId);
            [$browser, $platform] = $this->describeUserAgent($row->user_agent);

            return [
                'reference' => $isCurrent ? null : $this->referenceFor($sessionId),
                'is_current' => $isCurrent,
                'browser' => $browser,
                'platform' => $platform,
                'masked_ip' => $this->maskIp($row->ip_address),
                'last_activity' => CarbonImmutable::createFromTimestamp((int) $row->last_activity)
                    ->setTimezone((string) config('app.timezone', 'UTC')),
            ];
        });
    }

    public function revokeRemote(User $user, string $reference, string $currentSessionId): bool
    {
        if (! $this->isAvailable()) {
            return false;
        }

        return DB::transaction(function () use ($user, $reference, $currentSessionId): bool {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $targetSessionId = $this->resolveReference($lockedUser, $reference);

            if ($targetSessionId === null || hash_equals($currentSessionId, $targetSessionId)) {
                return false;
            }

            $deleted = DB::table(config('session.table', 'sessions'))
                ->where('user_id', $lockedUser->getKey())
                ->where('id', $targetSessionId)
                ->delete();

            if ($deleted !== 1) {
                return false;
            }

            $this->sessions->rotateRememberToken($lockedUser);
            $audit = AuditLogger::log('identity.session_revoked', 'identity', $lockedUser, [], [
                'result' => 'revoked',
                'sessions_revoked' => 1,
                'scope' => 'single',
            ]);

            if ($audit === null) {
                throw new RuntimeException('No se pudo registrar la revocación de sesión.');
            }

            $this->removeRequestMetadata($audit);

            return true;
        });
    }

    public function revokeOtherSessions(User $user, string $currentSessionId): int
    {
        if (! $this->isAvailable()) {
            return 0;
        }

        return DB::transaction(function () use ($user, $currentSessionId): int {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $revoked = $this->sessions->revokeOtherSessions($lockedUser, $currentSessionId);
            $this->sessions->rotateRememberToken($lockedUser);
            $audit = AuditLogger::log('identity.other_sessions_revoked', 'identity', $lockedUser, [], [
                'result' => 'revoked',
                'sessions_revoked' => $revoked,
                'scope' => 'all_others',
            ]);

            if ($audit === null) {
                throw new RuntimeException('No se pudo registrar la revocación de sesiones.');
            }

            $this->removeRequestMetadata($audit);

            return $revoked;
        });
    }

    private function resolveReference(User $user, string $reference): ?string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $reference) !== 1) {
            return null;
        }

        $sessionIds = DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->lockForUpdate()
            ->pluck('id');

        foreach ($sessionIds as $sessionId) {
            $sessionId = (string) $sessionId;

            if (hash_equals($this->referenceFor($sessionId), $reference)) {
                return $sessionId;
            }
        }

        return null;
    }

    private function referenceFor(string $sessionId): string
    {
        $key = $this->referenceKey();

        if ($key === null) {
            throw new RuntimeException('Session management is unavailable.');
        }

        return hash_hmac('sha256', $sessionId, $key);
    }

    private function referenceKey(): ?string
    {
        $configuredKey = config('app.key');

        if (! is_string($configuredKey) || trim($configuredKey) === '') {
            return null;
        }

        $keyMaterial = $configuredKey;
        if (str_starts_with($configuredKey, 'base64:')) {
            $decoded = base64_decode(substr($configuredKey, 7), true);

            if (! is_string($decoded) || $decoded === '') {
                return null;
            }

            $keyMaterial = $decoded;
        }

        return hash_hmac('sha256', self::REFERENCE_PURPOSE, $keyMaterial, true);
    }

    /** @return array{0: string, 1: string} */
    private function describeUserAgent(mixed $userAgent): array
    {
        $agent = is_string($userAgent) ? $userAgent : '';
        $browser = match (true) {
            preg_match('/\bEdg\//i', $agent) === 1 => 'Edge',
            preg_match('/\bOPR\//i', $agent) === 1 => 'Opera',
            preg_match('/\bChrome\//i', $agent) === 1 => 'Chrome',
            preg_match('/\bFirefox\//i', $agent) === 1 => 'Firefox',
            preg_match('/\bSafari\//i', $agent) === 1 => 'Safari',
            default => 'Navegador desconocido',
        };
        $platform = match (true) {
            preg_match('/iPhone|iPad|iPod/i', $agent) === 1 => 'iOS',
            preg_match('/Android/i', $agent) === 1 => 'Android',
            preg_match('/Windows/i', $agent) === 1 => 'Windows',
            preg_match('/Macintosh|Mac OS X/i', $agent) === 1 => 'macOS',
            preg_match('/Linux/i', $agent) === 1 => 'Linux',
            default => 'Plataforma desconocida',
        };

        return [$browser, $platform];
    }

    private function maskIp(mixed $ipAddress): string
    {
        if (! is_string($ipAddress) || filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            return 'IP no disponible';
        }

        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ipAddress);
            $parts[3] = 'xxx';

            return implode('.', $parts);
        }

        $binary = inet_pton($ipAddress);
        if ($binary === false) {
            return 'IP no disponible';
        }

        $groups = array_values(unpack('n8', $binary));

        return sprintf('%x:%x:%x:%x:xxxx:xxxx:xxxx:xxxx', ...array_slice($groups, 0, 4));
    }

    private function removeRequestMetadata(AuditLog $audit): void
    {
        $audit->forceFill([
            'ip_address' => null,
            'user_agent' => null,
        ])->saveQuietly();
    }
}
