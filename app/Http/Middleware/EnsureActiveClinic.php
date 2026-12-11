<?php

namespace App\Http\Middleware;

use App\Models\Prescription;
use App\Services\ClinicAccessResolver;
use App\Support\ControlledResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveClinic
{
    public function __construct(private readonly ClinicAccessResolver $clinicAccessResolver) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        if ($user->hasRole('super_admin')) {
            return $next($request);
        }

        $selectedClinicId = (int) ($user->current_clinic_id ?? $user->clinic_id ?? 0);
        $membership = $this->clinicAccessResolver->resolve($user);

        if (! $membership) {
            $routePrescription = $request->route('prescription');

            $this->terminateSession($request);

            if ($routePrescription instanceof Prescription) {
                $prescriptionClinicId = (int) $routePrescription
                    ->patient()
                    ->value('clinic_id');

                if ($selectedClinicId <= 0
                    || $prescriptionClinicId <= 0
                    || $prescriptionClinicId !== $selectedClinicId) {
                    return ControlledResponse::error(
                        $request,
                        404,
                        'RESOURCE_NOT_FOUND',
                    );
                }

                return ControlledResponse::error(
                    $request,
                    403,
                    'OPERATION_NOT_AUTHORIZED',
                );
            }

            if ($request->expectsJson()) {
                return ControlledResponse::jsonError(403, 'CLINIC_ACCESS_INACTIVE');
            }

            return redirect()
                ->route('login')
                ->with('status', "Tu acceso a la cl\u{00ED}nica ya no est\u{00E1} activo.");
        }

        return $next($request);
    }

    private function terminateSession(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
