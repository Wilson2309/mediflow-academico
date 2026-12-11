<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesClinic;

use App\Http\Requests\StorePatientRequest;
use App\Http\Requests\UpdatePatientRequest;
use App\Models\ClinicMembership;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ClinicAccessResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PatientController extends Controller
{
    use ResolvesClinic;

    public function __construct(
        private readonly ClinicAccessResolver $resolver,
    ) {}

    public function index(Request $request): View
    {
        $clinicId = $this->clinicId();
        $search = trim((string) $request->query('search'));
        $status = $request->query('status');
        $user = $request->user();
        $isDoctor = $this->isDoctorUser($user, $clinicId);
        $doctor = $isDoctor ? $this->authenticatedDoctor($user, $clinicId) : null;

        $patients = Patient::query()
            ->where('clinic_id', $clinicId)
            ->when($isDoctor, function ($query) use ($doctor) {
                if (! $doctor) {
                    $query->whereRaw('1 = 0');
                    return;
                }

                $query->where(function ($query) use ($doctor) {
                    $query->whereHas('appointments', fn ($query) => $query->where('doctor_id', $doctor->id))
                        ->orWhereHas('consultations', fn ($query) => $query->where('doctor_id', $doctor->id));
                });
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('identification_number', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('status', $status))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('patients.index', [
            'patients' => $patients,
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        $this->clinicId();

        return view('patients.create');
    }

    public function store(StorePatientRequest $request): RedirectResponse
    {
        $patient = Patient::create([
            ...$request->validated(),
            'clinic_id' => $this->clinicId(),
        ]);

        AuditLogger::log('patient.created', 'patients', $patient, [], AuditLogger::modelSnapshot($patient), 'Paciente creado.');

        return redirect()
            ->route('patients.index')
            ->with('success', 'Paciente creado correctamente.');
    }

    public function show(Patient $patient): View
    {
        $this->authorizePatientAccess($patient);

        return view('patients.show', [
            'patient' => $patient,
        ]);
    }

    public function edit(Patient $patient): View
    {
        $this->authorizePatientAccess($patient);

        return view('patients.edit', [
            'patient' => $patient,
        ]);
    }

    public function update(UpdatePatientRequest $request, Patient $patient): RedirectResponse
    {
        $this->authorizePatientAccess($patient);

        $old = AuditLogger::modelSnapshot($patient);
        $oldStatus = $patient->status;

        $patient->update($request->validated());

        AuditLogger::log($oldStatus === 'active' && $patient->status === 'inactive' ? 'patient.deactivated' : 'patient.updated', 'patients', $patient, $old, AuditLogger::modelSnapshot($patient), 'Paciente actualizado.');

        return redirect()
            ->route('patients.show', $patient)
            ->with('success', 'Paciente actualizado correctamente.');
    }

    public function destroy(Patient $patient): RedirectResponse
    {
        $this->authorizePatientAccess($patient);

        $old = AuditLogger::modelSnapshot($patient);
        AuditLogger::log('patient.deleted', 'patients', $patient, $old, [], 'Paciente eliminado.');

        $patient->delete();

        return redirect()
            ->route('patients.index')
            ->with('success', 'Paciente eliminado correctamente.');
    }


    private function authorizePatientAccess(Patient $patient): void
    {
        $clinicId = $this->clinicId();
        abort_if((int) $patient->clinic_id !== $clinicId, 403);

        $user = auth()->user();

        if ($this->isDoctorUser($user, $clinicId)) {
            $doctor = $this->authenticatedDoctor($user, $clinicId);
            abort_if(! $doctor || ! $this->patientBelongsToDoctor($patient, $doctor), 403);
        }
    }

    private function patientBelongsToDoctor(Patient $patient, Doctor $doctor): bool
    {
        return $patient->appointments()->where('doctor_id', $doctor->id)->exists()
            || $patient->consultations()->where('doctor_id', $doctor->id)->exists();
    }

    private function isDoctorUser(?User $user, int $clinicId): bool
    {
        return $this->activeMembershipForClinic($user, $clinicId)?->role?->name === 'medico';
    }

    private function authenticatedDoctor(?User $user, int $clinicId): ?Doctor
    {
        if (! $user?->id || ! $this->isDoctorUser($user, $clinicId)) {
            return null;
        }

        return Doctor::where('clinic_id', $clinicId)
            ->where('user_id', $user->id)
            ->first();
    }
    private function activeMembershipForClinic(?User $user, int $clinicId): ?ClinicMembership
    {
        if (! $user || $user->status !== 'active') {
            return null;
        }

        $membership = $this->resolver->resolve($user);

        if (! $membership
            || (int) $membership->clinic_id !== $clinicId
            || $membership->membership_status !== 'active'
            || $membership->role_id === null
            || ! $membership->role
            || $membership->role->guard_name !== 'web'
            || ! $membership->clinic
            || $membership->clinic->status !== 'active') {
            return null;
        }

        return $membership;
    }

}
