<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesClinic;
use App\Http\Requests\AppointmentAvailabilityRequest;
use App\Http\Requests\StoreAppointmentRequest;
use App\Http\Requests\UpdateAppointmentRequest;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Services\AppointmentBookingService;
use App\Services\ClinicAccessResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AppointmentController extends Controller
{
    use ResolvesClinic;

    public function __construct(
        private readonly ClinicAccessResolver $clinicAccessResolver,
        private readonly AppointmentBookingService $booking,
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
        $clinicId = $this->clinicId();
        $search = trim((string) $request->query('search'));
        $status = $request->query('status');
        $doctorId = $request->query('doctor_id');
        $date = $request->query('date');
        $doctor = $this->authenticatedDoctor();
        $appointmentUiContext = $this->appointmentUiContext($request->user(), $clinicId);
        $isDoctorView = $appointmentUiContext['isDoctorView'];

        $appointments = $this->booking->visible($request->user())
            ->with(['patient', 'doctor.user', 'service'])
            ->where('clinic_id', $clinicId)
            ->when($isDoctorView, function ($query) use ($doctor) {
                $doctor ? $query->where('doctor_id', $doctor->id) : $query->whereRaw('1 = 0');
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('reason', 'like', "%{$search}%")
                        ->orWhereHas('patient', function ($query) use ($search) {
                            $query->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('doctor', fn ($query) => $query->where('name', 'like', "%{$search}%"));
                });
            })
            ->when(in_array($status, ['scheduled', 'confirmed', 'completed', 'cancelled', 'no_show'], true), fn ($query) => $query->where('status', $status))
            ->when(! $isDoctorView && $doctorId, fn ($query) => $query->where('doctor_id', $doctorId))
            ->when($date, fn ($query) => $query->whereDate('appointment_date', $date))
            ->orderByDesc('appointment_date')
            ->orderBy('start_time')
            ->paginate(10)
            ->withQueryString();

        return view('appointments.index', [
            'appointments' => $appointments,
            'doctors' => $isDoctorView && $doctor ? collect([$doctor->loadMissing(['user', 'specialty'])]) : $this->doctors($clinicId, onlyActive: false),
            'search' => $search,
            'status' => $status,
            'doctorId' => $isDoctorView ? $doctor?->id : $doctorId,
            'date' => $date,
            'isDoctorView' => $isDoctorView,
            'appointmentPermissionNames' => $appointmentUiContext['appointmentPermissionNames'],
        ]);
    }

    public function create(Request $request): View
    {
        $clinicId = $this->clinicId();

        return view('appointments.create', [
            ...$this->formData($clinicId, prefillPatientId: $request->query('patient_id')),
            'prefillPatientId' => $request->query('patient_id'),
        ]);
    }

    public function store(StoreAppointmentRequest $request): RedirectResponse
    {
        $this->booking->save($request->user(), $request->validated());

        return redirect()->route('appointments.index')->with('success', 'Cita creada correctamente.');
    }

    public function show(Appointment $appointment): View
    {
        $this->authorizeAppointmentAccess($appointment);
        $appointment->load(['patient', 'doctor.user', 'doctor.specialty', 'service', 'consultation', 'payment']);
        $appointmentUiContext = $this->appointmentUiContext(auth()->user(), $this->clinicId());

        return view('appointments.show', [
            'appointment' => $appointment,
            'canStartConsultation' => $this->canStartConsultation($appointment),
            'appointmentPermissionNames' => $appointmentUiContext['appointmentPermissionNames'],
        ]);
    }

    public function edit(Appointment $appointment): View
    {
        $this->booking->authorize(auth()->user(), $appointment, 'appointments.update');
        $clinicId = $this->clinicId();

        return view('appointments.edit', [
            'appointment' => $appointment->load(['patient', 'doctor.user', 'doctor.specialty', 'service']),
            ...$this->formData($clinicId, appointment: $appointment),
            'prefillPatientId' => null,
        ]);
    }

    public function update(UpdateAppointmentRequest $request, Appointment $appointment): RedirectResponse
    {
        $appointment = $this->booking->save($request->user(), $request->validated(), $appointment);

        return redirect()->route('appointments.show', $appointment)->with('success', 'Cita actualizada correctamente.');
    }

    public function destroy(Appointment $appointment): RedirectResponse
    {
        $this->booking->delete(auth()->user(), $appointment);

        return redirect()->route('appointments.index')->with('success', 'Cita eliminada correctamente.');
    }

    public function searchPatients(Request $request): JsonResponse
    {
        $clinicId = $this->clinicId();
        $data = $request->validate(['q' => ['nullable', 'string', 'max:255']]);
        $term = trim($data['q'] ?? '');

        $patients = Patient::query()
            ->where('clinic_id', $clinicId)
            ->where('status', 'active')
            ->when($term !== '', function ($query) use ($term) {
                $query->where(function ($query) use ($term) {
                    $query->where('first_name', 'like', "%{$term}%")
                        ->orWhere('last_name', 'like', "%{$term}%")
                        ->orWhere('identification_number', 'like', "%{$term}%")
                        ->orWhere('phone', 'like', "%{$term}%")
                        ->orWhere('email', 'like', "%{$term}%");
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(12)
            ->get()
            ->map(fn (Patient $patient) => [
                'id' => $patient->id,
                'label' => trim($patient->full_name),
                'identification' => $patient->identification_number,
                'contact' => $patient->phone ?: $patient->email,
            ]);

        return response()->json($patients);
    }

    public function searchDoctors(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['bail', 'required', 'integer', 'min:1'],
            'service_id' => ['bail', 'required', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:255'],
        ]);
        $term = trim($data['q'] ?? '');
        $doctors = $this->booking->eligibleDoctors($request->user(), (int) $data['branch_id'], (int) $data['service_id'])
            ->with('specialty')->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
            ->where('name', 'like', "%{$term}%")->orWhere('license_number', 'like', "%{$term}%")
            ->orWhereHas('specialty', fn ($q) => $q->where('name', 'like', "%{$term}%"))))
            ->orderBy('name')->limit(12)->get()->map(fn (Doctor $doctor) => [
                'id' => $doctor->id, 'label' => $doctor->name,
                'specialty' => $doctor->specialty?->name, 'license' => $doctor->license_number,
            ]);

        return response()->json($doctors);
    }

    public function availability(AppointmentAvailabilityRequest $request): JsonResponse
    {
        return response()->json($this->booking->availability($request->user(), $request->validated()));
    }

    public function searchServices(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['bail', 'required', 'integer', 'min:1']]);

        return response()->json($this->booking->operationalServices($request->user(), (int) $data['branch_id'])
            ->map(fn ($service) => $service->only(['id', 'name', 'price', 'duration_minutes'])));
    }

    private function appointmentUiContext(?User $user, int $clinicId): array
    {
        $membership = $user ? $this->clinicAccessResolver->resolve($user) : null;
        $hasValidMembership = $user?->status === 'active'
            && $membership !== null
            && (int) $membership->clinic_id === $clinicId
            && $membership->membership_status === 'active'
            && $membership->role_id !== null
            && $membership->role !== null
            && $membership->role->guard_name === 'web'
            && $membership->clinic !== null
            && $membership->clinic->status === 'active';

        return [
            'appointmentPermissionNames' => $hasValidMembership
                ? $membership->role->permissions
                    ->where('guard_name', 'web')
                    ->mapWithKeys(fn ($permission) => [$permission->name => true])
                    ->all()
                : [],
            'isDoctorView' => $hasValidMembership && $membership->role->name === 'medico',
        ];
    }

    private function authorizeAppointmentAccess(Appointment $appointment): void
    {
        $this->booking->authorize(auth()->user(), $appointment);
    }

    private function canStartConsultation(Appointment $appointment): bool
    {
        $user = auth()->user();
        $membership = $user ? $this->clinicAccessResolver->resolve($user) : null;

        if (! $user || ! $membership || ! $this->clinicAccessResolver->allows($user, 'consultations.create')) {
            return false;
        }

        if (in_array($appointment->status, ['cancelled', 'no_show'], true)) {
            return false;
        }

        if ($appointment->consultation) {
            return false;
        }

        if ($membership->role?->name !== 'administrador' && $appointment->payment?->payment_status !== 'paid') {
            return false;
        }

        if ($this->isDoctorUser()) {
            $doctor = $this->authenticatedDoctor();

            return $doctor && (int) $appointment->doctor_id === (int) $doctor->id;
        }

        return true;
    }

    private function formData(int $clinicId, ?Appointment $appointment = null, mixed $prefillPatientId = null): array
    {
        $selectedPatientId = $this->normalizedFormId(old('patient_id', $appointment?->patient_id ?? $prefillPatientId));
        $selectedDoctorId = $this->normalizedFormId(old('doctor_id', $appointment?->doctor_id));
        $selectedServiceId = $this->normalizedFormId(old('service_id', $appointment?->service_id));
        $branches = $this->booking->branches(auth()->user(), $appointment ? 'appointments.update' : 'appointments.create');
        $selectedBranchId = $this->normalizedFormId(old('branch_id', $appointment?->branch_id
            ?? ($appointment ? null : auth()->user()->current_branch_id)));
        if (! $branches->contains('id', $selectedBranchId)) {
            $selectedBranchId = null;
        }

        return [
            'selectedPatient' => $selectedPatientId ? Patient::where('clinic_id', $clinicId)->find($selectedPatientId) : null,
            'selectedDoctor' => $selectedDoctorId ? Doctor::with(['user', 'specialty'])->where('clinic_id', $clinicId)->find($selectedDoctorId) : null,
            'branches' => $branches,
            'branchInputId' => $selectedBranchId ? (string) $selectedBranchId : '',
            'services' => $selectedBranchId ? $this->booking->operationalServices(auth()->user(), $selectedBranchId) : collect(),
            'patientInputId' => $selectedPatientId ? (string) $selectedPatientId : '',
            'doctorInputId' => $selectedDoctorId ? (string) $selectedDoctorId : '',
            'serviceInputId' => $selectedServiceId ? (string) $selectedServiceId : '',
        ];
    }

    private function normalizedFormId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) || preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
            return null;
        }

        $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $validated === false ? null : $validated;
    }

    private function doctors(int $clinicId, bool $onlyActive = true)
    {
        return Doctor::with(['user', 'specialty'])
            ->where('clinic_id', $clinicId)
            ->whereIn('id', app(AppointmentBookingService::class)->visible(auth()->user())->select('doctor_id'))
            ->when($onlyActive, fn ($query) => $query->where('status', 'active'))
            ->get()
            ->sortBy(fn (Doctor $doctor) => $doctor->name ?? '');
    }

    private function isDoctorUser(): bool
    {
        $user = auth()->user();

        return $user
            && $this->clinicAccessResolver->resolve($user)?->role?->name === 'medico';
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
}
