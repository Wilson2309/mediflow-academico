<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'appointment_id' => null,
            'clinic_id' => fn (array $attributes) => isset($attributes['appointment_id'])
                ? Appointment::findOrFail($attributes['appointment_id'])->clinic_id
                : Clinic::factory()->create()->id,
            'patient_id' => fn (array $attributes) => isset($attributes['appointment_id'])
                ? Appointment::findOrFail($attributes['appointment_id'])->patient_id
                : Patient::factory()->create(['clinic_id' => $attributes['clinic_id']])->id,
            'service_id' => fn (array $attributes) => isset($attributes['appointment_id'])
                ? Appointment::findOrFail($attributes['appointment_id'])->service_id
                : Service::factory()->create(['clinic_id' => $attributes['clinic_id']])->id,
            'amount' => fake()->randomFloat(2, 10, 300),
            'payment_method' => fake()->randomElement(['cash', 'card', 'transfer', 'other']),
            'payment_status' => 'pending',
            'payment_date' => null,
            'notes' => fake()->sentence(),
        ];
    }

    public function forAppointment(Appointment $appointment): static
    {
        return $this->state(fn () => [
            'clinic_id' => $appointment->clinic_id,
            'patient_id' => $appointment->patient_id,
            'appointment_id' => $appointment->id,
            'service_id' => $appointment->service_id,
        ]);
    }
}
