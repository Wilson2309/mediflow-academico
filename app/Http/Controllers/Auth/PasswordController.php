<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\NotCurrentPassword;
use App\Services\AuditLogger;
use App\Services\IdentitySessionService;
use App\Support\Identity\IdentityPasswordPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => [...IdentityPasswordPolicy::rules(), new NotCurrentPassword($user->password)],
        ]);

        $revoked = DB::transaction(function () use ($user, $validated): int {
            $user->forceFill(['password' => Hash::make($validated['password'])])->save();
            $sessions = app(IdentitySessionService::class);
            $sessions->rotateRememberToken($user);
            $revoked = $sessions->revokeOtherSessions($user, request()->session()->getId());
            AuditLogger::log('identity.password_changed', 'identity', $user, [], ['sessions_revoked' => $revoked]);

            return $revoked;
        });

        $request->session()->regenerate();

        return back()->with('status', 'password-updated');
    }
}
