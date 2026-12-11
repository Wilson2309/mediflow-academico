<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Services\PrimaryBranchService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Clinic>
 */
class ClinicFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterCreating(function (Clinic $clinic): void {
            app(PrimaryBranchService::class)->ensureForClinic($clinic);
        });
    }

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'ruc' => fake()->unique()->numerify('#############'),
            'phone' => fake()->numerify('09########'),
            'email' => fake()->unique()->companyEmail(),
            'address' => fake()->address(),
            'status' => 'active',
        ];
    }
}
