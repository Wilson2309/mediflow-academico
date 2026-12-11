<?php

namespace App\Http\Controllers;

use App\Services\IdentitySessionManagementService;
use App\Support\ControlledResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

final class ProfileSessionController extends Controller
{
    public function index(Request $request, IdentitySessionManagementService $sessions): View
    {
        $available = $sessions->isAvailable();

        return view('profile.sessions.index', [
            'available' => $available,
            'sessions' => $available
                ? $sessions->listFor($request->user(), $request->session()->getId())
                : collect(),
        ]);
    }

    public function destroy(
        Request $request,
        string $sessionReference,
        IdentitySessionManagementService $sessions,
    ): RedirectResponse|JsonResponse|Response {
        if (! $sessions->isAvailable()) {
            return $this->unavailable($request);
        }

        if (! $sessions->revokeRemote(
            $request->user(),
            $sessionReference,
            $request->session()->getId(),
        )) {
            return ControlledResponse::error($request, 404, 'RESOURCE_NOT_FOUND');
        }

        $request->session()->regenerate(true);

        if ($request->expectsJson()) {
            return ControlledResponse::jsonSuccess('SESSION_REVOKED');
        }

        return redirect()->route('profile.sessions.index')
            ->with('status', 'La sesión remota fue cerrada correctamente.');
    }

    public function destroyOthers(
        Request $request,
        IdentitySessionManagementService $sessions,
    ): RedirectResponse|JsonResponse {
        if (! $sessions->isAvailable()) {
            return $this->unavailable($request);
        }

        $revoked = $sessions->revokeOtherSessions(
            $request->user(),
            $request->session()->getId(),
        );
        $request->session()->regenerate(true);

        if ($request->expectsJson()) {
            return ControlledResponse::jsonSuccess('OTHER_SESSIONS_REVOKED');
        }

        return redirect()->route('profile.sessions.index')->with(
            'status',
            $revoked === 1
                ? 'Se cerró una sesión remota.'
                : "Se cerraron {$revoked} sesiones remotas.",
        );
    }

    private function unavailable(Request $request): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return ControlledResponse::jsonError(409, 'SESSION_MANAGEMENT_UNAVAILABLE');
        }

        return redirect()->route('profile.sessions.index')->with(
            'session_management_error',
            'La gestión de sesiones no está disponible con la configuración actual.',
        );
    }
}
