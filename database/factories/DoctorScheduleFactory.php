<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;

/** @extends Factory<DoctorSchedule> */
class DoctorScheduleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'clinic_id' => fn (array $a) => Doctor::findOrFail($a['doctor_id'])->clinic_id,
            'branch_id' => function (array $a) {
                $doctor = Doctor::findOrFail($a['doctor_id']);
                $branch = $doctor->branches()->first() ?? Branch::factory()->create(['clinic_id' => $a['clinic_id']]);
                $doctor->branches()->syncWithoutDetaching([$branch->id => ['clinic_id' => $a['clinic_id']]]);

                return $branch->id;
            },
            'weekday' => 1,
            'start_time' => '08:00:00',
            'end_time' => '12:00:00',
            'status' => 'active',
        ];
    }

    /** Explicit relationships must already be professionally assigned; never grant account access. */
    public function forAssignment(Doctor $doctor, Branch $branch): static
    {
        if ((int) $doctor->clinic_id !== (int) $branch->clinic_id || ! $doctor->branches()->whereKey($branch->id)->exists()) {
            throw new InvalidArgumentException('A same-Clinic doctor_branch assignment is required.');
        }

        return $this->state(['doctor_id' => $doctor->id, 'branch_id' => $branch->id, 'clinic_id' => $doctor->clinic_id]);
    }

    public function inactive(): static
    {
        return $this->state(['status' => 'inactive']);
    }
}
