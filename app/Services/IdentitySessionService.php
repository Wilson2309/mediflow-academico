<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class IdentitySessionService
{
    public function revokeOtherSessions(User $user, ?string $currentSessionId): int
    {
        if (! $this->supportsDatabaseSessions()) {
            return 0;
        }

        $query = DB::table(config('session.table', 'sessions'))->where('user_id', $user->getKey());

        if ($currentSessionId !== null && $currentSessionId !== '') {
            $query->where('id', '!=', $currentSessionId);
        }

        return $query->delete();
    }

    public function revokeAllSessions(User $user): int
    {
        if (! $this->supportsDatabaseSessions()) {
            return 0;
        }

        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->delete();
    }

    public function rotateRememberToken(User $user): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }

    public function supportsDatabaseSessions(): bool
    {
        return config('session.driver') === 'database'
            && Schema::hasTable(config('session.table', 'sessions'));
    }
}
