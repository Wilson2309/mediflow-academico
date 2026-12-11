<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Service;
use App\Models\User;

/** Explicit test configuration, never an application fallback. */
trait StructuredBookingFixtures
{
    private function grantClinicBranches(User $actor): void
    {
        $ids = Branch::where('clinic_id', $actor->current_clinic_id ?? $actor->clinic_id)->pluck('id');
        $actor->branches()->syncWithoutDetaching($ids->mapWithKeys(fn ($id) => [$id => ['clinic_id' => $actor->clinic_id]])->all());
    }

    private function configureBookingDoctor(Doctor $doctor): int
    {
        $branch = $doctor->clinic->primaryBranch()->sole();
        $doctor->branches()->syncWithoutDetaching([$branch->id => ['clinic_id' => $doctor->clinic_id]]);
        for ($day = 1; $day <= 7; $day++) {
            DoctorSchedule::unguarded(fn () => DoctorSchedule::firstOrCreate([
                'doctor_id' => $doctor->id, 'branch_id' => $branch->id, 'weekday' => $day,
            ], ['clinic_id' => $doctor->clinic_id, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'status' => 'active']));
        }

        return (int) $branch->id;
    }

    private function configureBookingService(Service $service): void
    {
        $branch = $service->clinic->primaryBranch()->sole();
        $service->branches()->syncWithoutDetaching([$branch->id => ['clinic_id' => $service->clinic_id]]);
    }
}
