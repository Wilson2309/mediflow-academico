<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDoctorRequest;
use App\Http\Requests\UpdateDoctorRequest;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Specialty;
use App\Services\BranchAccessResolver;
use App\Services\DoctorManagementService;
use App\Support\ControlledResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DoctorController extends Controller
{
    public function __construct(private readonly DoctorManagementService $doctors) {}

    public function index(Request $request): View
    {
        $clinic = $this->doctors->clinic($request->user(), 'doctors.view');
        $search = trim((string) $request->query('search'));
        $status = $request->query('status');
        $specialtyId = $request->query('specialty_id');

        $doctors = $this->doctors->visibleDoctors($request->user(), $clinic)
            ->with(['user', 'specialty', 'branches'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('license_number', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('status', $status))
            ->when($specialtyId, fn ($query) => $query->where('specialty_id', $specialtyId))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('doctors.index', [
            'doctors' => $doctors,
            'specialties' => $this->activeSpecialties(),
            'search' => $search,
            'status' => $status,
            'specialtyId' => $specialtyId,
        ]);
    }

    public function create(): View
    {
        $clinic = $this->doctors->clinic(auth()->user(), 'doctors.create');

        return view('doctors.create', $this->formData($clinic));
    }

    public function store(StoreDoctorRequest $request): RedirectResponse
    {
        $this->doctors->save($request->user(), $request->validated());

        return redirect()->route('doctors.index')->with('success', 'Medico creado correctamente.');
    }

    public function show(Doctor $doctor): View
    {
        $this->doctors->authorizeDoctor(auth()->user(), $doctor, 'doctors.view');

        return view('doctors.show', ['doctor' => $doctor->load(['user', 'specialty', 'branches'])]);
    }

    public function edit(Doctor $doctor): View
    {
        $clinic = $this->doctors->authorizeDoctor(auth()->user(), $doctor, 'doctors.update');

        return view('doctors.edit', $this->formData($clinic, $doctor));
    }

    public function update(UpdateDoctorRequest $request, Doctor $doctor): RedirectResponse
    {
        $doctor = $this->doctors->save($request->user(), $request->validated(), $doctor);
        $clinic = $this->doctors->clinic($request->user(), 'doctors.view');
        $destination = $this->doctors->visibleDoctors($request->user(), $clinic)
            ->whereKey($doctor->getKey())->exists()
                ? route('doctors.show', $doctor)
                : route('doctors.index');

        return redirect($destination)->with('success', 'Medico actualizado correctamente.');
    }

    private function formData(Clinic $clinic, ?Doctor $doctor = null): array
    {
        return [
            'doctor' => $doctor?->load(['user', 'specialty', 'branches']),
            'specialties' => Specialty::query()->where('status', 'active')
                ->when($doctor?->specialty_id, fn ($query) => $query->orWhere('id', $doctor->specialty_id))
                ->orderBy('name')->get(),
            'linkableUsers' => $this->doctors->linkableUsers($clinic, $doctor)->orderBy('name')->get(['id', 'name', 'email']),
            'assignableBranches' => app(BranchAccessResolver::class)->accessibleBranches(auth()->user(), $clinic),
        ];
    }

    public function destroy(Request $request, Doctor $doctor): RedirectResponse|JsonResponse
    {
        $outcome = DB::transaction(function () use ($doctor): string {
            [$actor] = $this->doctors->lockActorContext(auth()->user(), 'doctors.delete');
            $lockedDoctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->getKey());
            $this->doctors->authorizeDoctor($actor, $lockedDoctor, 'doctors.delete', true);

            if ($lockedDoctor->appointments()->exists()
                || $lockedDoctor->consultations()->exists()
                || $lockedDoctor->prescriptions()->exists()) {
                return 'blocked';
            }

            if ($lockedDoctor->schedules()->exists()) {
                return 'schedules';
            }

            $lockedDoctor->delete();

            return 'deleted';
        }, 3);

        if ($outcome === 'schedules') {
            $message = 'El médico tiene horarios guardados, incluidos históricos. Consérvalos y mantén al médico inactivo, o desactiva y elimina explícitamente los bloques antes de eliminarlo.';

            return $request->expectsJson()
                ? ControlledResponse::jsonError(409, 'DOCTOR_HAS_SCHEDULES', ['message' => $message])
                : back()->with('error', $message);
        }

        if ($outcome === 'blocked') {
            if ($request->expectsJson()) {
                return ControlledResponse::jsonError(409, 'DOCTOR_REQUIRES_DEACTIVATION');
            }

            return back()->with('error', 'El médico no puede eliminarse. Inactívelo para conservar la trazabilidad.');
        }

        if ($request->expectsJson()) {
            return ControlledResponse::jsonSuccess('OPERATION_COMPLETED');
        }

        return redirect()
            ->route('doctors.index')
            ->with('success', 'Medico eliminado correctamente.');
    }

    private function activeSpecialties()
    {
        return Specialty::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->get();
    }
}
