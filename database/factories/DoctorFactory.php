<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Specialty;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;

/** @extends Factory<Doctor> */
class DoctorFactory extends Factory
{
    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'user_id' => null,
            'name' => fn (array $attributes) => ($attributes['user_id'] ? User::find($attributes['user_id'])?->name : null) ?? fake()->name(),
            'email' => null,
            'specialty_id' => Specialty::factory(),
            'license_number' => fake()->unique()->bothify('MED-####??'),
            'phone' => fake()->numerify('09########'),
            'consultation_fee' => fake()->randomFloat(2, 20, 150),
            'status' => 'active',
        ];
    }

    public function withoutUser(): static
    {
        return $this->state(['user_id' => null]);
    }

    public function withUser(User $user, ?Clinic $clinic = null): static
    {
        return $this->state([
            'user_id' => $user->id,
            'clinic_id' => $clinic?->id ?? $user->current_clinic_id,
            'name' => $user->name,
        ]);
    }

    /** @param array<int, Branch> $branches */
    public function withBranches(array $branches): static
    {
        return $this->afterCreating(function (Doctor $doctor) use ($branches) {
            $assignments = [];
            foreach ($branches as $branch) {
                if ((int) $branch->clinic_id !== (int) $doctor->clinic_id) {
                    throw new InvalidArgumentException('Doctor branch must belong to the same Clinic.');
                }
                $assignments[$branch->id] = ['clinic_id' => $doctor->clinic_id];
            }
            $doctor->branches()->syncWithoutDetaching($assignments);
        });
    }
}
