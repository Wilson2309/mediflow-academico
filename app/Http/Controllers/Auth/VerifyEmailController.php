<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;

class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->guest(route('login'));
        }

        if (! $this->belongsToCurrentUser($request, $user)) {
            throw new InvalidSignatureException;
        }

        if ($user->hasVerifiedEmail()) {
            return redirect()->intended($this->destination($user).'?verified=1');
        }

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
            AuditLogger::log('identity.email_verified', 'identity', $user);
        }

        return redirect()->intended($this->destination($user).'?verified=1');
    }

    private function belongsToCurrentUser(Request $request, User $user): bool
    {
        return hash_equals((string) $user->getKey(), (string) $request->route('id'))
            && hash_equals(
                sha1($user->getEmailForVerification()),
                (string) $request->route('hash'),
            );
    }

    private function destination(User $user): string
    {
        return $user->hasRole('super_admin', 'web')
            ? route('profile.edit', absolute: false)
            : route('dashboard', absolute: false);
    }
}
