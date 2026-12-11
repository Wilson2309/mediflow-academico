<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesClinic;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Payment;
use App\Services\AppointmentBookingService;
use App\Services\BranchReadScope;
use App\Services\ClinicAccessResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DailyAgendaController extends Controller
{
    use ResolvesClinic;

    private BranchReadScope $branchScope;

    public function __construct(
        private readonly ClinicAccessResolver $clinicAccessResolver,
    ) {}

    public function index(Request $request): View
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string'],
            'doctor_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'payment_status' => ['nullable', 'string'],
        ]);
        $this->branchScope = BranchReadScope::forRequest($request, 'appointments.view');
        $clinicId = $this->branchScope->clinicId;
        $user = $request->user();
        $membership = $user ? $this->clinicAccessResolver->resolve($user) : null;
        $hasValidVisualMembership = $user?->status === 'active'
            && $membership !== null
            && (int) $membership->clinic_id === $clinicId
            && $membership->membership_status === 'active'
            && $membership->role_id !== null
            && $membership->role !== null
            && $membership->role->guard_name === 'web'
            && $membership->clinic !== null
            && $membership->clinic->status === 'active';
        $agendaPermissionNames = $hasValidVisualMembership
            ? $membership->role->permissions
                ->where('guard_name', 'web')
                ->mapWithKeys(fn ($permission) => [$permission->name => true])
                ->all()
            : [];
        $isClinicAdministrator = $hasValidVisualMembership && $membership->role->name === 'administrador';
        $isDoctorView = $hasValidVisualMembership && $membership->role->name === 'medico';
        $doctor = $isDoctorView ? $this->authenticatedDoctor() : null;
        $date = $this->selectedDate($request);
        $search = trim((string) $request->query('search'));
        $appointmentStatus = $request->query('status');
        $paymentStatus = $request->query('payment_status');
        $doctorId = $request->query('doctor_id');

        $agendaQuery = $this->branchScope->appointments(Appointment::query())
            ->with(['patient', 'doctor.user', 'doctor.specialty', 'service', 'payment', 'consultation'])
            ->where('clinic_id', $clinicId)
            ->whereDate('appointment_date', $date)
            ->when($isDoctorView, function ($query) use ($doctor) {
                $doctor ? $query->where('doctor_id', $doctor->id) : $query->whereRaw('1 = 0');
            })
            ->when(! $isDoctorView && $doctorId, fn ($query) => $query->where('doctor_id', $doctorId))
            ->when(in_array($appointmentStatus, $this->appointmentStatuses(), true), fn ($query) => $query->where('status', $appointmentStatus))
            ->when(in_array($paymentStatus, $this->paymentStatuses(), true), function ($query) use ($paymentStatus) {
                if ($paymentStatus === 'without_payment') {
                    $query->doesntHave('payment');

                    return;
                }

                $query->whereHas('payment', fn ($query) => $query->where('payment_status', $paymentStatus));
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('reason', 'like', "%{$search}%")
                        ->orWhereHas('patient', function ($query) use ($search) {
                            $query->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('identification_number', 'like', "%{$search}%");
                        })
                        ->orWhereHas('doctor', fn ($query) => $query->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('service', fn ($query) => $query->where('name', 'like', "%{$search}%"));
                });
            });

        $summaryQuery = clone $agendaQuery;
        $appointments = $agendaQuery
            ->orderBy('start_time')
            ->orderBy('id')
            ->paginate(15)
            ->withQueryString();

        return view('daily-agenda.index', [
            ...$this->branchScope->viewData(),
            'appointments' => $appointments,
            'doctors' => $isDoctorView && $doctor ? collect([$doctor->loadMissing(['user', 'specialty'])]) : $this->doctors($clinicId),
            'selectedDate' => $date,
            'search' => $search,
            'status' => $appointmentStatus,
            'paymentStatus' => $paymentStatus,
            'doctorId' => $isDoctorView ? $doctor?->id : $doctorId,
            'isDoctorView' => $isDoctorView,
            'agendaPermissionNames' => $agendaPermissionNames,
            'isClinicAdministrator' => $isClinicAdministrator,
            'summary' => [
                'total' => (clone $summaryQuery)->count(),
                'pending_payments' => (clone $summaryQuery)->whereHas('payment', fn ($query) => $query->where('payment_status', 'pending'))->count(),
                'paid' => (clone $summaryQuery)->whereHas('payment', fn ($query) => $query->whereIn('appointment_id', $this->branchScope->appointments(Appointment::query())->select('appointments.id'))
                    ->where('payment_status', 'paid'))->count(),
                'completed' => (clone $summaryQuery)->where('status', 'completed')->count(),
                'cancelled_or_no_show' => (clone $summaryQuery)->whereIn('status', ['cancelled', 'no_show'])->count(),
                'income' => isset($agendaPermissionNames['payments.view'])
                    ? $this->incomeForDate($clinicId, $date, $isDoctorView, $doctor)
                    : 0,
            ],
        ]);
    }

    public function cancel(Appointment $appointment, Request $request): RedirectResponse
    {
        $this->authorizeStatusChange($appointment);

        if (! in_array($appointment->status, ['cancelled', 'completed'], true)) {
            app(AppointmentBookingService::class)->save($request->user(), ['status' => 'cancelled'], $appointment);
        }

        return redirect()
            ->route('daily-agenda.index', ['date' => $appointment->appointment_date?->toDateString()])
            ->with('success', 'Cita cancelada desde agenda.');
    }

    public function markNoShow(Appointment $appointment, Request $request): RedirectResponse
    {
        $this->authorizeStatusChange($appointment);

        if (! in_array($appointment->status, ['cancelled', 'completed'], true)) {
            app(AppointmentBookingService::class)->save($request->user(), ['status' => 'no_show'], $appointment);
        }

        return redirect()
            ->route('daily-agenda.index', ['date' => $appointment->appointment_date?->toDateString()])
            ->with('success', 'Cita marcada como no asistio.');
    }

    private function selectedDate(Request $request): string
    {
        $date = (string) $request->query('date');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
            return $date;
        }

        return today(config('app.timezone', 'America/Guayaquil'))->toDateString();
    }

    private function incomeForDate(int $clinicId, string $date, bool $isDoctorView, ?Doctor $doctor): float
    {
        return (float) Payment::where('clinic_id', $clinicId)
            ->whereIn('appointment_id', $this->branchScope->appointments(Appointment::query())->select('appointments.id'))
            ->where('payment_status', 'paid')
            ->whereDate('payment_date', $date)
            ->when($isDoctorView, function ($query) use ($doctor) {
                $doctor
                    ? $query->whereHas('appointment', fn ($query) => $query->where('doctor_id', $doctor->id))
                    : $query->whereRaw('1 = 0');
            })
            ->sum('amount');
    }

    private function authorizeStatusChange(Appointment $appointment): void
    {
        app(AppointmentBookingService::class)->authorize(auth()->user(), $appointment, 'appointments.update');
        $user = auth()->user();
        abort_unless($user && $this->clinicAccessResolver->allows($user, 'appointments.update'), 403);

        if ($this->isDoctorUser()) {
            $doctor = $this->authenticatedDoctor();
            abort_if(! $doctor || (int) $appointment->doctor_id !== (int) $doctor->id, 403);
        }
    }

    private function doctors(int $clinicId)
    {
        return Doctor::with(['user', 'specialty'])
            ->where('clinic_id', $clinicId)
            ->whereIn('id', $this->branchScope->appointments(Appointment::query())->select('doctor_id'))
            ->where('status', 'active')
            ->get()
            ->sortBy(fn (Doctor $doctor) => $doctor->name ?? '');
    }

    private function authenticatedDoctor(): ?Doctor
    {
        $user = auth()->user();

        if (! $user?->id) {
            return null;
        }

        return Doctor::where('clinic_id', $this->clinicId())
            ->where('user_id', $user->id)
            ->first();
    }

    private function isDoctorUser(): bool
    {
        $user = auth()->user();

        return $user
            && $this->clinicAccessResolver->resolve($user)?->role?->name === 'medico';
    }

    private function appointmentStatuses(): array
    {
        return ['scheduled', 'confirmed', 'completed', 'cancelled', 'no_show'];
    }

    private function paymentStatuses(): array
    {
        return ['pending', 'paid', 'cancelled', 'refunded', 'without_payment'];
    }
}
