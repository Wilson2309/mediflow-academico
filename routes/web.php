<?php

use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\ClinicSettingsController;
use App\Http\Controllers\ConsultationController;
use App\Http\Controllers\DailyAgendaController;
use App\Http\Controllers\DoctorController;
use App\Http\Controllers\DoctorScheduleController;
use App\Http\Controllers\FinancialAuditController;
use App\Http\Controllers\MedicalRecordController;
use App\Http\Controllers\MfaController;
use App\Http\Controllers\PatientController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PrescriptionController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileSessionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\StatisticsController;
use App\Http\Controllers\SwitchBranchController;
use App\Http\Controllers\SwitchClinicController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserInvitationAcceptanceController;
use App\Http\Controllers\UserInvitationController;
use App\Http\Middleware\AuthorizePrescriptionSign;
use App\Http\Middleware\MfaSecurityHeaders;
use App\Http\Middleware\UserInvitationSecurityHeaders;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\Service;
use App\Models\User;
use App\Services\BranchReadScope;
use App\Services\ClinicAccessResolver;
use App\Support\ControlledResponse;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$identityManagementPasswordTimeout = (int) config(
    'identity.password_confirmation.identity_management_timeout_seconds',
    1200,
);
$prescriptionSignPasswordTimeout = (int) config(
    'identity.password_confirmation.prescription_sign_timeout_seconds',
    300,
);

Route::get('/', function () {
    return view('welcome');
});

Route::get('/invitations/accept', [UserInvitationAcceptanceController::class, 'show'])
    ->middleware(UserInvitationSecurityHeaders::class)
    ->name('invitations.accept.form');
Route::post('/invitations/accept', [UserInvitationAcceptanceController::class, 'acceptNew'])
    ->middleware([UserInvitationSecurityHeaders::class, 'throttle:5,1,invitations-accept-new:'])
    ->name('invitations.accept.new');
Route::post('/invitations/accept-existing', [UserInvitationAcceptanceController::class, 'acceptExisting'])
    ->middleware([UserInvitationSecurityHeaders::class, 'throttle:5,1,invitations-accept-existing:'])
    ->name('invitations.accept.existing');
Route::get('/invitations/{token}', [UserInvitationAcceptanceController::class, 'consume'])
    ->middleware([UserInvitationSecurityHeaders::class, 'throttle:10,1,invitations-consume:'])
    ->where('token', '[0-9a-fA-F]{64}')
    ->name('invitations.consume');

Route::get('/verificar-receta/{code}', [PrescriptionController::class, 'verify'])
    ->middleware('throttle:prescription-verification')
    ->name('prescriptions.verify');

Route::get('/dashboard', function () {
    $branchScope = BranchReadScope::forRequest(request(), 'dashboard.view');
    $user = auth()->user();
    $resolver = app(ClinicAccessResolver::class);
    $membership = $user ? $resolver->resolve($user) : null;
    $clinicId = $membership?->clinic_id;
    $clinicalPermissions = $membership?->role?->guard_name === 'web'
        ? $membership->role->permissions->where('guard_name', 'web')->pluck('name')
        : collect();
    $allowsClinic = static fn (string $permission): bool => $clinicalPermissions->contains($permission);
    $dashboardPermissionNames = $clinicalPermissions
        ->mapWithKeys(fn (string $permission) => [$permission => true])
        ->all();
    $isDoctorDashboard = $membership?->role?->name === 'medico';
    $doctor = $isDoctorDashboard && $clinicId
        ? Doctor::where('clinic_id', $clinicId)->where('user_id', $user->id)->first()
        : null;
    $canViewFinance = $allowsClinic('payments.view') || $allowsClinic('reports.financial');
    $localNow = now(config('app.timezone', 'America/Guayaquil'));
    $localToday = $localNow->toDateString();

    $patientCount = $clinicId && $allowsClinic('patients.view')
        ? Patient::where('clinic_id', $clinicId)
            ->when($isDoctorDashboard, function ($query) use ($doctor) {
                if (! $doctor) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $query->where(function ($query) use ($doctor) {
                    $query->whereHas('appointments', fn ($query) => $query->where('doctor_id', $doctor->id))
                        ->orWhereHas('consultations', fn ($query) => $query->where('doctor_id', $doctor->id));
                });
            })
            ->count()
        : 0;
    $activeDoctorCount = $clinicId && $allowsClinic('doctors.view')
        ? Doctor::where('clinic_id', $clinicId)->where('status', 'active')->count()
        : 0;
    $todayAppointmentCount = $clinicId && $allowsClinic('appointments.view')
        ? $branchScope->appointments(Appointment::query())
            ->when($isDoctorDashboard, function ($query) use ($doctor) {
                $doctor ? $query->where('doctor_id', $doctor->id) : $query->whereRaw('1 = 0');
            })
            ->whereDate('appointment_date', $localToday)
            ->whereIn('status', ['scheduled', 'confirmed'])
            ->count()
        : 0;
    $consultationCount = $clinicId && $allowsClinic('consultations.view')
        ? $branchScope->consultations(Consultation::query())
            ->when($isDoctorDashboard, function ($query) use ($doctor) {
                $doctor ? $query->where('doctor_id', $doctor->id) : $query->whereRaw('1 = 0');
            })
            ->count()
        : 0;
    $activePrescriptionCount = $clinicId && $allowsClinic('prescriptions.view')
        ? $branchScope->prescriptions(Prescription::query())
            ->when($isDoctorDashboard, function ($query) use ($doctor) {
                $doctor ? $query->where('doctor_id', $doctor->id) : $query->whereRaw('1 = 0');
            })
            ->where('status', 'active')
            ->count()
        : 0;
    $monthlyPaidIncome = $clinicId && $canViewFinance
        ? $branchScope->payments(Payment::query())
            ->where('payment_status', 'paid')
            ->whereMonth('payment_date', $localNow->month)
            ->whereYear('payment_date', $localNow->year)
            ->sum('amount')
        : 0;
    $pendingPaymentsCount = $clinicId && $canViewFinance
        ? $branchScope->payments(Payment::query())->where('payment_status', 'pending')->count()
        : 0;
    $activeServiceCount = $clinicId && $allowsClinic('services.view')
        ? Service::where('clinic_id', $clinicId)->where('status', 'active')->count()
        : 0;
    $activeUserCount = $clinicId && $allowsClinic('users.view')
        ? User::where('status', 'active')
            ->whereHas('memberships', fn ($query) => $query
                ->where('clinic_id', $clinicId)
                ->where('membership_status', 'active'))->count()
        : 0;
    $upcomingAppointments = $clinicId && $allowsClinic('appointments.view')
        ? $branchScope->appointments(Appointment::query())->with(['patient', 'doctor.user', 'service'])
            ->where('clinic_id', $clinicId)
            ->when($isDoctorDashboard, function ($query) use ($doctor) {
                $doctor ? $query->where('doctor_id', $doctor->id) : $query->whereRaw('1 = 0');
            })
            ->whereDate('appointment_date', '>=', $localToday)
            ->whereIn('status', ['scheduled', 'confirmed'])
            ->orderBy('appointment_date')
            ->orderBy('start_time')
            ->limit(5)
            ->get()
        : collect();

    return view('dashboard', [
        ...$branchScope->viewData(),
        'patientCount' => $patientCount,
        'activeDoctorCount' => $activeDoctorCount,
        'todayAppointmentCount' => $todayAppointmentCount,
        'consultationCount' => $consultationCount,
        'activePrescriptionCount' => $activePrescriptionCount,
        'monthlyPaidIncome' => $monthlyPaidIncome,
        'pendingPaymentsCount' => $pendingPaymentsCount,
        'activeServiceCount' => $activeServiceCount,
        'activeUserCount' => $activeUserCount,
        'upcomingAppointments' => $upcomingAppointments,
        'isDoctorDashboard' => $isDoctorDashboard,
        'dashboardPermissionNames' => $dashboardPermissionNames,
    ]);
})->middleware(['auth', 'verified', 'active_clinic', 'clinic_permission:dashboard.view'])->name('dashboard');

Route::middleware(['auth', 'verified'])->group(function () use ($prescriptionSignPasswordTimeout) {
    $protectedResource = static function (
        string $uri,
        string $controller,
        string $permission,
        ?Closure $missing = null,
    ): void {
        $registrations = [
            Route::resource($uri, $controller)->only(['create', 'store'])->middleware(['active_clinic', "clinic_permission:{$permission}.create"]),
            Route::resource($uri, $controller)->only(['index', 'show'])->middleware(['active_clinic', "clinic_permission:{$permission}.view"]),
            Route::resource($uri, $controller)->only(['edit', 'update'])->middleware(['active_clinic', "clinic_permission:{$permission}.update"]),
            Route::resource($uri, $controller)->only('destroy')->middleware(['active_clinic', "clinic_permission:{$permission}.delete"]),
        ];

        if ($missing) {
            foreach ($registrations as $registration) {
                $registration->missing($missing);
            }
        }
    };
    $prescriptionMissing = static fn (Request $request) => ControlledResponse::error(
        $request, 404, 'RESOURCE_NOT_FOUND',
    );
    $consultationMissing = static fn (Request $request) => ControlledResponse::error(
        $request, 404, 'RESOURCE_NOT_FOUND',
    );

    $protectedResource('patients', PatientController::class, 'patients');
    $protectedResource('doctors', DoctorController::class, 'doctors');
    Route::get('doctors/{doctor}/schedules', [DoctorScheduleController::class, 'index'])
        ->middleware(['active_clinic', 'clinic_permission:doctors.view'])->name('doctors.schedules.index');
    Route::middleware(['active_clinic', 'clinic_permission:doctors.update'])->group(function () {
        Route::post('doctors/{doctor}/schedules', [DoctorScheduleController::class, 'store'])->name('doctors.schedules.store');
        Route::get('doctors/{doctor}/schedules/{schedule}/edit', [DoctorScheduleController::class, 'edit'])->whereNumber('schedule')->name('doctors.schedules.edit');
        Route::match(['put', 'patch'], 'doctors/{doctor}/schedules/{schedule}', [DoctorScheduleController::class, 'update'])->whereNumber('schedule')->name('doctors.schedules.update');
        Route::delete('doctors/{doctor}/schedules/{schedule}', [DoctorScheduleController::class, 'destroy'])->whereNumber('schedule')->name('doctors.schedules.destroy');
    });
    Route::get('daily-agenda', [DailyAgendaController::class, 'index'])->middleware(['active_clinic', 'clinic_permission:appointments.view'])->name('daily-agenda.index');
    Route::patch('daily-agenda/appointments/{appointment}/cancel', [DailyAgendaController::class, 'cancel'])->middleware(['active_clinic', 'clinic_permission:appointments.update'])->name('daily-agenda.appointments.cancel');
    Route::patch('daily-agenda/appointments/{appointment}/no-show', [DailyAgendaController::class, 'markNoShow'])->middleware(['active_clinic', 'clinic_permission:appointments.update'])->name('daily-agenda.appointments.no-show');
    Route::get('appointments/patients/search', [AppointmentController::class, 'searchPatients'])->middleware(['active_clinic', 'clinic_permission:appointments.create|appointments.update'])->name('appointments.patients.search');
    Route::get('appointments/services/search', [AppointmentController::class, 'searchServices'])->middleware(['active_clinic', 'clinic_permission:appointments.create|appointments.update'])->name('appointments.services.search');
    Route::get('appointments/doctors/search', [AppointmentController::class, 'searchDoctors'])->middleware(['active_clinic', 'clinic_permission:appointments.create|appointments.update'])->name('appointments.doctors.search');
    Route::get('appointments/availability', [AppointmentController::class, 'availability'])->middleware(['active_clinic', 'clinic_permission:appointments.create|appointments.update'])->name('appointments.availability');
    $protectedResource('appointments', AppointmentController::class, 'appointments');
    $protectedResource('consultations', ConsultationController::class, 'consultations', $consultationMissing);
    $protectedResource('medical-records', MedicalRecordController::class, 'medical_records');
    Route::get('prescriptions/{prescription}/print', [PrescriptionController::class, 'print'])
        ->middleware(['active_clinic', 'clinic_permission:prescriptions.view'])
        ->missing($prescriptionMissing)
        ->name('prescriptions.print');
    Route::get('prescriptions/{prescription}/pdf', [PrescriptionController::class, 'pdf'])
        ->middleware(['active_clinic', 'clinic_permission:prescriptions.view'])
        ->missing($prescriptionMissing)
        ->name('prescriptions.pdf');
    Route::post('prescriptions/{prescription}/send-email', [PrescriptionController::class, 'sendEmail'])
        ->middleware([
            'active_clinic',
            'clinic_permission:prescriptions.view',
            'clinic_permission:prescriptions.send',
            'throttle:prescription-email',
        ])
        ->missing($prescriptionMissing)
        ->name('prescriptions.send-email');
    Route::post('prescriptions/{prescription}/sign', [PrescriptionController::class, 'sign'])
        ->middleware(['active_clinic', 'clinic_permission:prescriptions.sign', AuthorizePrescriptionSign::class, RequirePassword::using(passwordTimeoutSeconds: $prescriptionSignPasswordTimeout)])
        ->missing($prescriptionMissing)
        ->name('prescriptions.sign');
    Route::resource('prescriptions', PrescriptionController::class)
        ->only(['create', 'store'])
        ->middleware(['active_clinic', 'clinic_permission:prescriptions.create']);
    Route::resource('prescriptions', PrescriptionController::class)
        ->only('index')
        ->middleware(['active_clinic', 'clinic_permission:prescriptions.view']);

    $prescriptionBoundRoutes = [
        Route::resource('prescriptions', PrescriptionController::class)->only('show')
            ->middleware(['active_clinic', 'clinic_permission:prescriptions.view']),
        Route::resource('prescriptions', PrescriptionController::class)->only(['edit', 'update'])
            ->middleware(['active_clinic', 'clinic_permission:prescriptions.update']),
        Route::resource('prescriptions', PrescriptionController::class)->only('destroy')
            ->middleware(['active_clinic', 'clinic_permission:prescriptions.delete']),
    ];

    foreach ($prescriptionBoundRoutes as $prescriptionBoundRoute) {
        $prescriptionBoundRoute->missing($prescriptionMissing);
    }
    Route::get('payments/{payment}/receipt', [PaymentController::class, 'receipt'])->middleware(['active_clinic', 'clinic_permission:payments.view'])->name('payments.receipt');
    Route::get('payments/{payment}/receipt/print', [PaymentController::class, 'receiptPrint'])->middleware(['active_clinic', 'clinic_permission:payments.view'])->name('payments.receipt.print');
    $protectedResource('payments', PaymentController::class, 'payments');
    $protectedResource('services', ServiceController::class, 'services');
    Route::get('users/create', [UserController::class, 'create'])
        ->middleware(['active_clinic', 'clinic_permission:users.create'])
        ->name('users.create');
    Route::post('users', [UserInvitationController::class, 'store'])
        ->middleware(['active_clinic', 'clinic_permission:users.create'])
        ->name('users.store');
    Route::get('users', [UserController::class, 'index'])
        ->middleware(['active_clinic', 'clinic_permission:users.view'])
        ->name('users.index');
    Route::get('users/{user}', [UserController::class, 'show'])
        ->middleware(['active_clinic', 'clinic_permission:users.view'])
        ->name('users.show');
    Route::get('users/{user}/edit', [UserController::class, 'edit'])
        ->middleware(['active_clinic', 'clinic_permission:users.update'])
        ->name('users.edit');
    Route::match(['put', 'patch'], 'users/{user}', [UserController::class, 'update'])
        ->middleware(['active_clinic', 'clinic_permission:users.update'])
        ->name('users.update');
    Route::delete('users/{user}', [UserController::class, 'destroy'])
        ->middleware(['active_clinic', 'clinic_permission:users.delete'])
        ->name('users.destroy');
    Route::post('user-invitations', [UserInvitationController::class, 'store'])
        ->middleware(['active_clinic', 'clinic_permission:users.create'])
        ->name('user-invitations.store');
    Route::post('user-invitations/{userInvitation}/resend', [UserInvitationController::class, 'resend'])
        ->middleware(['active_clinic', 'clinic_permission:users.create'])
        ->name('user-invitations.resend');
    Route::delete('user-invitations/{userInvitation}', [UserInvitationController::class, 'revoke'])
        ->middleware(['active_clinic', 'clinic_permission:users.create'])
        ->name('user-invitations.revoke');

    Route::get('statistics', [StatisticsController::class, 'index'])->middleware(['active_clinic', 'clinic_permission:statistics.view'])->name('statistics.index');
    Route::get('statistics/data', [StatisticsController::class, 'data'])->middleware(['active_clinic', 'clinic_permission:statistics.view'])->name('statistics.data');
    Route::get('statistics/print', [StatisticsController::class, 'printView'])->middleware(['active_clinic', 'clinic_permission:statistics.view'])->name('statistics.print');
    Route::get('statistics/export/pdf', [StatisticsController::class, 'exportPdf'])->middleware(['active_clinic', 'clinic_permission:statistics.view'])->name('statistics.export.pdf');
    Route::get('reports', [ReportController::class, 'index'])->middleware(['active_clinic', 'clinic_permission:reports.view'])->name('reports.index');
    Route::get('reports/appointments', [ReportController::class, 'appointments'])->middleware(['active_clinic', 'clinic_permission:reports.appointments'])->name('reports.appointments');
    Route::get('reports/appointments/export/pdf', [ReportController::class, 'appointmentsPdf'])->middleware(['active_clinic', 'clinic_permission:reports.appointments'])->name('reports.appointments.export.pdf');
    Route::get('reports/appointments/export/csv', [ReportController::class, 'appointmentsCsv'])->middleware(['active_clinic', 'clinic_permission:reports.appointments'])->name('reports.appointments.export.csv');
    Route::get('reports/appointments/export/xlsx', [ReportController::class, 'appointmentsXlsx'])->middleware(['active_clinic', 'clinic_permission:reports.appointments'])->name('reports.appointments.export.xlsx');
    Route::get('reports/appointments/print', [ReportController::class, 'appointmentsPrint'])->middleware(['active_clinic', 'clinic_permission:reports.appointments'])->name('reports.appointments.print');
    Route::get('reports/clinical', [ReportController::class, 'clinical'])->middleware(['active_clinic', 'clinic_permission:reports.clinical'])->name('reports.clinical');
    Route::get('reports/clinical/export/pdf', [ReportController::class, 'clinicalPdf'])->middleware(['active_clinic', 'clinic_permission:reports.clinical'])->name('reports.clinical.export.pdf');
    Route::get('reports/clinical/export/csv', [ReportController::class, 'clinicalCsv'])->middleware(['active_clinic', 'clinic_permission:reports.clinical'])->name('reports.clinical.export.csv');
    Route::get('reports/clinical/export/xlsx', [ReportController::class, 'clinicalXlsx'])->middleware(['active_clinic', 'clinic_permission:reports.clinical'])->name('reports.clinical.export.xlsx');
    Route::get('reports/clinical/print', [ReportController::class, 'clinicalPrint'])->middleware(['active_clinic', 'clinic_permission:reports.clinical'])->name('reports.clinical.print');
    Route::get('reports/financial', [ReportController::class, 'financial'])->middleware(['active_clinic', 'clinic_permission:reports.financial'])->name('reports.financial');
    Route::get('reports/financial/export/pdf', [ReportController::class, 'financialPdf'])->middleware(['active_clinic', 'clinic_permission:reports.financial'])->name('reports.financial.export.pdf');
    Route::get('reports/financial/export/csv', [ReportController::class, 'financialCsv'])->middleware(['active_clinic', 'clinic_permission:reports.financial'])->name('reports.financial.export.csv');
    Route::get('reports/financial/export/xlsx', [ReportController::class, 'financialXlsx'])->middleware(['active_clinic', 'clinic_permission:reports.financial'])->name('reports.financial.export.xlsx');
    Route::get('reports/financial/print', [ReportController::class, 'financialPrint'])->middleware(['active_clinic', 'clinic_permission:reports.financial'])->name('reports.financial.print');
    Route::get('financial-audit', [FinancialAuditController::class, 'index'])->middleware(['active_clinic', 'clinic_permission:reports.financial'])->name('financial-audit.index');
    Route::get('reports/patients', [ReportController::class, 'patients'])->middleware(['active_clinic', 'clinic_permission:reports.patients'])->name('reports.patients');
    Route::get('reports/doctors', [ReportController::class, 'doctors'])->middleware(['active_clinic', 'clinic_permission:reports.doctors'])->name('reports.doctors');
    Route::get('reports/services', [ReportController::class, 'services'])->middleware(['active_clinic', 'clinic_permission:reports.services'])->name('reports.services');
    Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware(['active_clinic', 'clinic_permission:audit_logs.view'])->name('audit-logs.index');
    Route::get('settings/clinic', [ClinicSettingsController::class, 'edit'])->middleware(['active_clinic', 'clinic_permission:settings.clinic.view'])->name('settings.clinic.edit');
    Route::match(['put', 'patch'], 'settings/clinic', [ClinicSettingsController::class, 'update'])->middleware(['active_clinic', 'clinic_permission:settings.clinic.update'])->name('settings.clinic.update');


});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

});

Route::middleware(['auth', 'verified', MfaSecurityHeaders::class])
    ->prefix('profile/mfa')
    ->name('profile.mfa.')
    ->group(function () use ($identityManagementPasswordTimeout): void {
        Route::get('/', [MfaController::class, 'show'])
            ->middleware(RequirePassword::using(passwordTimeoutSeconds: $identityManagementPasswordTimeout))
            ->name('show');
        Route::post('/setup', [MfaController::class, 'setup'])
            ->middleware(RequirePassword::using(passwordTimeoutSeconds: $identityManagementPasswordTimeout))
            ->name('setup');
        Route::post('/confirm', [MfaController::class, 'confirm'])
            ->middleware([
                RequirePassword::using(passwordTimeoutSeconds: $identityManagementPasswordTimeout),
                'throttle:5,1,mfa-confirm:',
            ])
            ->name('confirm');
        Route::post('/recovery-codes/regenerate', [MfaController::class, 'regenerateRecoveryCodes'])
            ->middleware([
                RequirePassword::using(passwordTimeoutSeconds: $identityManagementPasswordTimeout),
                'throttle:mfa-lifecycle',
            ])
            ->name('recovery.regenerate');
        Route::post('/reset', [MfaController::class, 'reset'])
            ->middleware([
                RequirePassword::using(passwordTimeoutSeconds: $identityManagementPasswordTimeout),
                'throttle:mfa-lifecycle',
            ])
            ->name('reset');
    });

Route::middleware(['auth', 'verified', MfaSecurityHeaders::class])
    ->prefix('profile/sessions')
    ->name('profile.sessions.')
    ->group(function () use ($identityManagementPasswordTimeout): void {
        Route::get('/', [ProfileSessionController::class, 'index'])
            ->middleware(RequirePassword::using(passwordTimeoutSeconds: $identityManagementPasswordTimeout))
            ->name('index');
        Route::delete('/others', [ProfileSessionController::class, 'destroyOthers'])
            ->middleware([
                RequirePassword::using(passwordTimeoutSeconds: $identityManagementPasswordTimeout),
                'throttle:identity-session-management',
            ])
            ->name('destroy-others');
        Route::delete('/{sessionReference}', [ProfileSessionController::class, 'destroy'])
            ->middleware([
                RequirePassword::using(passwordTimeoutSeconds: $identityManagementPasswordTimeout),
                'throttle:identity-session-management',
            ])
            ->where('sessionReference', '[a-f0-9]{64}')
            ->name('destroy');
    });

Route::post('/switch-clinic/{clinic}', SwitchClinicController::class)
    ->middleware(['auth', 'verified'])
    ->name('switch-clinic');
Route::post('/switch-branch', SwitchBranchController::class)
    ->middleware(['auth', 'verified', 'active_clinic', 'throttle:30,1'])
    ->name('switch-branch');

require __DIR__.'/auth.php';
