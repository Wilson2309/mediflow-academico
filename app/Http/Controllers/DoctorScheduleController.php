<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveDoctorScheduleRequest;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Services\DoctorScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DoctorScheduleController extends Controller
{
    public function __construct(private readonly DoctorScheduleService $schedules) {}

    public function index(Request $request, Doctor $doctor): View
    {
        return view('doctors.schedules.index', [
            'doctor' => $doctor,
            'branches' => $this->schedules->branches($request->user(), $doctor),
            'schedules' => $this->schedules->listing($request->user(), $doctor),
            'weekdays' => DoctorSchedule::WEEKDAYS,
        ]);
    }

    public function store(SaveDoctorScheduleRequest $request, Doctor $doctor): RedirectResponse
    {
        $this->schedules->save($request->user(), $doctor, $request->validated());

        return redirect()->route('doctors.schedules.index', $doctor)->with('success', 'Horario creado correctamente.');
    }

    public function edit(Request $request, Doctor $doctor, string $schedule): View
    {
        $schedule = $this->schedules->find($request->user(), $doctor, $schedule);

        return view('doctors.schedules.edit', [
            'doctor' => $doctor,
            'schedule' => $schedule,
            'assigned' => $doctor->branches()->whereKey($schedule->branch_id)->exists(),
            'weekdays' => DoctorSchedule::WEEKDAYS,
        ]);
    }

    public function update(SaveDoctorScheduleRequest $request, Doctor $doctor, string $schedule): RedirectResponse
    {
        $this->schedules->save($request->user(), $doctor, $request->validated(), $schedule);

        return redirect()->route('doctors.schedules.index', $doctor)->with('success', 'Horario actualizado correctamente.');
    }

    public function destroy(Request $request, Doctor $doctor, string $schedule): RedirectResponse
    {
        $visible = $this->schedules->delete($request->user(), $doctor, $schedule);

        return redirect()->to($visible ? route('doctors.schedules.index', $doctor) : route('doctors.index'))
            ->with('success', 'Bloque inactivo eliminado.');
    }
}
