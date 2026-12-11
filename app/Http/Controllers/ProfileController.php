<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\ClinicMembership;
use App\Models\Prescription;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\IdentitySessionService;
use App\Support\ControlledResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        if (strtolower($request->user()->email) === 'administracion-protegida@example.test'
            && strtolower($request->validated('email')) !== 'administracion-protegida@example.test') {
            throw ValidationException::withMessages([
                'email' => 'El correo del administrador principal no puede cambiarse.',
            ]);
        }

        $user = $request->user();
        $validated = $request->safe()->except('current_password');
        $user->fill($validated);

        if ($user->isDirty('email')) {
            if (! Hash::check((string) $request->input('current_password'), $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => 'La contraseña actual es incorrecta.',
                ]);
            }

            DB::transaction(function () use ($user, $request): void {
                $user->email_verified_at = null;
                $user->save();
                $sessions = app(IdentitySessionService::class);
                $sessions->rotateRememberToken($user);
                $revoked = $sessions->revokeOtherSessions($user, $request->session()->getId());
                AuditLogger::log('identity.email_changed', 'identity', $user, [], ['sessions_revoked' => $revoked]);
            });

            $request->session()->regenerate();
            $user->sendEmailVerificationNotification();
        } else {
            $user->save();
        }

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse|JsonResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        if (strtolower($user->email) === 'administracion-protegida@example.test') {
            return Redirect::route('profile.edit')->withErrors([
                'password' => 'El administrador principal de MediFlow no puede eliminarse.',
            ], 'userDeletion');
        }

        $outcome = DB::transaction(function () use ($user): string {
            $deletionContext = $this->lockAdministratorDeletionContext((int) $user->getKey());
            $lockedUser = $deletionContext['user'];

            if ($deletionContext['last_administrator']) {
                return 'last_administrator';
            }

            $hasSignatureAttribution = Prescription::query()
                ->where('signed_by_user_id', $lockedUser->id)
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($hasSignatureAttribution) {
                return 'blocked';
            }

            $lockedUser->delete();

            return 'deleted';
        });

        if ($outcome === 'last_administrator') {
            return Redirect::route('profile.edit')->withErrors([
                'password' => 'El último administrador de la clínica no puede eliminarse.',
            ], 'userDeletion');
        }

        if ($outcome === 'blocked') {
            if ($request->expectsJson()) {
                return ControlledResponse::jsonError(409, 'USER_REQUIRES_DEACTIVATION');
            }

            return Redirect::route('profile.edit')->withErrors([
                'password' => 'La cuenta no puede eliminarse. Debe inactivarse para conservar la trazabilidad.',
            ], 'userDeletion');
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    /** @return array{user: User, last_administrator: bool} */
    private function lockAdministratorDeletionContext(int $userId): array
    {
        $clinicIds = ClinicMembership::query()
            ->where('user_id', $userId)
            ->where('membership_status', 'active')
            ->whereNotNull('role_id')
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('role', fn ($query) => $query
                ->where('name', 'administrador')
                ->where('guard_name', 'web'))
            ->orderBy('clinic_id')
            ->orderBy('id')
            ->pluck('clinic_id')
            ->map(fn ($clinicId): int => (int) $clinicId)
            ->unique()
            ->sort()
            ->values();

        $administratorMemberships = ClinicMembership::query()
            ->whereIn('clinic_id', $clinicIds)
            ->where('membership_status', 'active')
            ->whereNotNull('role_id')
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('role', fn ($query) => $query
                ->where('name', 'administrador')
                ->where('guard_name', 'web'))
            ->orderBy('clinic_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'clinic_id', 'user_id', 'role_id', 'membership_status']);

        $affectedClinicIds = $administratorMemberships
            ->where('user_id', $userId)
            ->pluck('clinic_id')
            ->map(fn ($clinicId): int => (int) $clinicId)
            ->unique()
            ->sort()
            ->values();

        $candidateUserIds = $administratorMemberships
            ->whereIn('clinic_id', $affectedClinicIds)
            ->pluck('user_id')
            ->push($userId)
            ->map(fn ($candidateUserId): int => (int) $candidateUserId)
            ->unique()
            ->sort()
            ->values();

        $lockedUsers = User::query()
            ->whereIn('id', $candidateUserIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (User $candidate): int => (int) $candidate->getKey());

        $lockedUser = $lockedUsers->get($userId);

        if (! $lockedUser) {
            throw (new ModelNotFoundException)->setModel(User::class, [$userId]);
        }

        foreach ($affectedClinicIds as $clinicId) {
            $activeAdministratorCount = $administratorMemberships
                ->where('clinic_id', $clinicId)
                ->pluck('user_id')
                ->map(fn ($candidateUserId): int => (int) $candidateUserId)
                ->unique()
                ->filter(fn (int $candidateUserId): bool => $lockedUsers->get($candidateUserId)?->status === 'active')
                ->count();

            if ($activeAdministratorCount <= 1) {
                return [
                    'user' => $lockedUser,
                    'last_administrator' => true,
                ];
            }
        }

        return [
            'user' => $lockedUser,
            'last_administrator' => false,
        ];
    }
}
