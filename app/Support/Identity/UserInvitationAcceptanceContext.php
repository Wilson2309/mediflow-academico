<?php

namespace App\Support\Identity;

use App\Models\UserInvitation;
use Illuminate\Http\Request;

final class UserInvitationAcceptanceContext
{
    public const SESSION_KEY = 'invitation_acceptance';

    public function remember(Request $request, UserInvitation $invitation): void
    {
        $request->session()->put(self::SESSION_KEY, [
            'invitation_id' => (int) $invitation->getKey(),
            'validated_at' => now()->timestamp,
        ]);
    }

    public function invitation(Request $request): ?UserInvitation
    {
        $context = $request->session()->get(self::SESSION_KEY);

        if (! $this->isValidContext($context)) {
            $this->forget($request);

            return null;
        }

        $now = now()->timestamp;
        $expiresAt = $context['validated_at'] + ($this->ttlMinutes() * 60);

        if ($context['validated_at'] > $now || $expiresAt <= $now) {
            $this->forget($request);

            return null;
        }

        $invitation = UserInvitation::query()
            ->pending()
            ->with(['clinic', 'role', 'clinicAssignments'])
            ->find($context['invitation_id']);

        if (! $invitation) {
            $this->forget($request);
        }

        return $invitation;
    }

    public function forget(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    private function isValidContext(mixed $context): bool
    {
        if (! is_array($context)) {
            return false;
        }

        $keys = array_keys($context);
        sort($keys);

        return $keys === ['invitation_id', 'validated_at']
            && is_int($context['invitation_id'])
            && $context['invitation_id'] > 0
            && is_int($context['validated_at'])
            && $context['validated_at'] > 0;
    }

    private function ttlMinutes(): int
    {
        return max(1, (int) config('identity.invitations.acceptance_session_minutes', 15));
    }
}
