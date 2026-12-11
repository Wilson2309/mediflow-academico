<?php

namespace App\Providers;

use App\Models\ClinicMembership;
use App\Models\Payment;
use App\Models\Prescription;
use App\Services\BranchAccessResolver;
use App\Services\BranchReadScope;
use App\Services\ClinicAccessResolver;
use App\Support\ControlledResponse;
use App\Support\Identity\EmailNormalizer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as ViewInstance;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('mfa-login-challenge', function (Request $request): array {
            $userId = (int) $request->session()->get('identity.mfa_login.user_id', 0);
            $ipHash = hash('sha256', (string) $request->ip());
            $e2eLocal = app()->environment('local');
            $response = static function (Request $request, array $headers) {
                if ($request->expectsJson()) {
                    return ControlledResponse::jsonError(429, 'RATE_LIMITED')
                        ->withHeaders($headers);
                }

                return response()->view('auth.mfa-challenge', [
                    'rateLimited' => true,
                ], 429, $headers);
            };

            return [
                Limit::perMinute($e2eLocal ? 20 : 5)
                    ->by("mfa-login:user:{$userId}:ip:{$ipHash}")
                    ->response($response),
                Limit::perMinutes(15, $e2eLocal ? 100 : 15)
                    ->by("mfa-login:user:{$userId}")
                    ->response($response),
            ];
        });

        RateLimiter::for('mfa-lifecycle', function (Request $request): array {
            $userId = (int) ($request->user()?->getKey() ?? 0);
            $ipHash = hash('sha256', (string) $request->ip());
            $response = static function (Request $request, array $headers) {
                if ($request->expectsJson()) {
                    return ControlledResponse::jsonError(429, 'RATE_LIMITED')
                        ->withHeaders($headers);
                }

                return response('', 429, $headers);
            };

            return [
                Limit::perMinute(5)
                    ->by("mfa-lifecycle:user:{$userId}:ip:{$ipHash}")
                    ->response($response),
                Limit::perMinutes(15, 15)
                    ->by("mfa-lifecycle:user:{$userId}")
                    ->response($response),
            ];
        });

        RateLimiter::for('identity-session-management', function (Request $request): array {
            $userId = (int) ($request->user()?->getKey() ?? 0);
            $ipHash = hash('sha256', (string) $request->ip());
            $response = static function (Request $request, array $headers) {
                if ($request->expectsJson()) {
                    return ControlledResponse::jsonError(429, 'RATE_LIMITED')
                        ->withHeaders($headers);
                }

                return response('', 429, $headers);
            };

            return [
                Limit::perMinute(10)
                    ->by("identity-sessions:user:{$userId}:ip:{$ipHash}")
                    ->response($response),
                Limit::perMinutes(15, 30)
                    ->by("identity-sessions:user:{$userId}")
                    ->response($response),
            ];
        });

        RateLimiter::for('password-reset', function (Request $request): array {
            $emailHash = hash('sha256', EmailNormalizer::normalize((string) $request->input('email', '')));
            $ipHash = hash('sha256', (string) $request->ip());

            return [
                Limit::perMinute(5)->by('password-reset:ip:'.$ipHash),
                Limit::perMinutes(15, 3)->by('password-reset:email:'.$emailHash),
            ];
        });

        RateLimiter::for('prescription-email', function (Request $request): array {
            $user = $request->user();
            $clinicId = (int) ($user?->activeClinicId() ?? 0);
            $routePrescription = $request->route('prescription');
            $prescriptionId = $routePrescription instanceof Prescription
                ? (int) $routePrescription->getKey()
                : (int) $routePrescription;
            $manualEmail = trim((string) $request->input('email', ''));
            $recipientScope = $manualEmail !== ''
                ? 'manual:'.hash('sha256', mb_strtolower($manualEmail))
                : 'patient:prescription:'.$prescriptionId;
            $response = static function (Request $request, array $headers) {
                if ($request->expectsJson()) {
                    return ControlledResponse::jsonError(429, 'RATE_LIMITED')
                        ->withHeaders($headers);
                }

                return response('', 429, $headers);
            };

            return [
                Limit::perMinute(5)
                    ->by("prescription-email:user:{$user?->id}:clinic:{$clinicId}")
                    ->response($response),
                Limit::perMinutes(15, 2)
                    ->by("prescription-email:prescription:{$prescriptionId}")
                    ->response($response),
                Limit::perDay(50)
                    ->by("prescription-email:clinic:{$clinicId}")
                    ->response($response),
                Limit::perHour(3)
                    ->by("prescription-email:recipient:{$recipientScope}")
                    ->response($response),
            ];
        });

        RateLimiter::for('prescription-verification', function (Request $request): array {
            $rawCode = (string) $request->route('code');
            $normalizedCode = mb_strtoupper(trim(mb_substr($rawCode, 0, 64)));
            $codeHash = hash('sha256', $normalizedCode);
            $ipHash = hash('sha256', (string) $request->ip());
            $privacyHeaders = [
                'Cache-Control' => 'no-store, private, max-age=0',
                'Pragma' => 'no-cache',
                'Referrer-Policy' => 'no-referrer',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive',
                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
                'Content-Security-Policy' => "frame-ancestors 'none'; base-uri 'self'; form-action 'none'; object-src 'none'",
            ];
            $response = static function (Request $request, array $headers) use ($privacyHeaders) {
                $responseHeaders = array_merge($headers, $privacyHeaders);

                if ($request->expectsJson()) {
                    return ControlledResponse::jsonError(429, 'RATE_LIMITED')
                        ->withHeaders($responseHeaders);
                }

                return response()->view('prescriptions.verify', [
                    'status' => 'rate_limited',
                    'verificationCode' => null,
                    'prescriptionDate' => null,
                ], 429, $responseHeaders);
            };

            return [
                Limit::perMinute(20)
                    ->by("prescription-verification:ip-minute:{$ipHash}")
                    ->response($response),
                Limit::perMinute(5)
                    ->by("prescription-verification:ip-code:{$ipHash}:{$codeHash}")
                    ->response($response),
                Limit::perDay(200)
                    ->by("prescription-verification:ip-day:{$ipHash}")
                    ->response($response),
            ];
        });

        View::composer('layouts.app', function (ViewInstance $view): void {
            $user = request()->user();
            $resolver = app(ClinicAccessResolver::class);
            $membership = $user ? $resolver->resolve($user) : null;

            $isValidMembership = $user?->status === 'active'
                && $membership?->membership_status === 'active'
                && $membership->role_id !== null
                && $membership->role !== null
                && $membership->role->guard_name === 'web'
                && $membership->clinic !== null
                && $membership->clinic->status === 'active';

            if (! $isValidMembership) {
                $membership = null;
            }

            $canAccessSuperAdmin = $user?->can('super_admin.access') ?? false;
            $clinic = $membership?->clinic;
            $clinicId = $membership?->clinic_id;
            $branchContext = $user && $clinic
                ? app(BranchAccessResolver::class)->resolveContext($user, $clinic, $membership)
                : [
                    'currentBranch' => null,
                    'availableBranches' => collect(),
                ];
            $currentBranch = $branchContext['currentBranch'];
            $availableBranches = $branchContext['availableBranches'];
            $roleName = $membership?->role?->name
                ?? ($canAccessSuperAdmin ? 'super_admin' : 'sin_rol');
            $roleLabel = match ($roleName) {
                'administrador' => 'Administrador',
                'medico' => 'Medico',
                'caja_finanzas' => 'Caja Finanzas',
                'recepcionista' => 'Recepcionista',
                'super_admin' => 'Super Admin',
                'sin_rol' => 'Rol no disponible',
                default => str($roleName)->replace('_', ' ')->title()->toString(),
            };
            $permissionNames = $membership?->role?->permissions
                ->filter(fn ($permission) => $permission->guard_name === 'web')
                ->mapWithKeys(fn ($permission) => [$permission->name => true])
                ->all() ?? [];

            $clinics = $user
                ? ClinicMembership::query()
                    ->where('user_id', $user->id)
                    ->where('membership_status', 'active')
                    ->whereNotNull('role_id')
                    ->whereHas('role', fn ($query) => $query->where('guard_name', 'web'))
                    ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
                    ->with(['clinic', 'role'])
                    ->join('clinics', 'clinic_user.clinic_id', '=', 'clinics.id')
                    ->orderBy('clinics.name')
                    ->orderBy('clinics.id')
                    ->select('clinic_user.*')
                    ->get()
                    ->map(fn (ClinicMembership $clinicMembership) => $clinicMembership->clinic)
                    ->filter()
                    ->values()
                : collect();

            $pendingPaymentsBadge = $clinicId !== null && $currentBranch !== null && isset($permissionNames['payments.view'])
                ? Payment::query()
                    ->where('clinic_id', $clinicId)
                    ->whereHas('appointment', fn ($query) => $query
                        ->where('clinic_id', $clinicId)
                        ->where('branch_id', $currentBranch->id))
                    ->where('payment_status', 'pending')
                    ->count()
                : 0;
            $canViewFinancialAudit = $user && $clinic && isset($permissionNames['reports.financial'])
                && BranchReadScope::forActor($user, 'reports.financial')->organization;
            $homeHref = isset($permissionNames['dashboard.view'])
                ? route('dashboard')
                : route('profile.edit');

            $view->with([
                'currentClinic' => $clinic,
                'availableClinics' => $clinics,
                'currentBranch' => $currentBranch,
                'availableBranches' => $availableBranches,
                'clinicUiUser' => $user,
                'clinicUiMembership' => $membership,
                'clinicUiClinic' => $clinic,
                'clinicUiClinicId' => $clinicId,
                'clinicUiRoleName' => $roleName,
                'clinicUiRoleLabel' => $roleLabel,
                'clinicUiPermissionNames' => $permissionNames,
                'clinicUiClinics' => $clinics,
                'clinicUiHasMultipleClinics' => $clinics->count() > 1,
                'clinicUiCurrentBranch' => $currentBranch,
                'clinicUiAvailableBranches' => $availableBranches,
                'clinicUiPendingPaymentsBadge' => $pendingPaymentsBadge,
                'clinicUiHomeHref' => $homeHref,
                'clinicUiCanViewFinancialAudit' => $canViewFinancialAudit,
            ]);
        });
    }
}
