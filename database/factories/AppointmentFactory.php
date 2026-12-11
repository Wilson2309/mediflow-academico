<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'branch_id' => null,
            'patient_id' => fn (array $attributes) => Patient::factory()->create([
                'clinic_id' => $attributes['clinic_id'],
            ])->id,
            'doctor_id' => fn (array $attributes) => Doctor::factory()->create([
                'clinic_id' => $attributes['clinic_id'],
            ])->id,
            'service_id' => fn (array $attributes) => Service::factory()->create([
                'clinic_id' => $attributes['clinic_id'],
            ])->id,
            'appointment_date' => fake()->dateTimeBetween('now', '+1 month')->format('Y-m-d'),
            'start_time' => fake()->time('H:i'),
            'end_time' => null,
            'reason' => fake()->sentence(),
            'status' => 'scheduled',
            'notes' => fake()->sentence(),
        ];
    }
}
