<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Clinic;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'name' => fake()->company().' - Sucursal',
            'status' => 'active',
            'is_primary' => null,
            'address' => fake()->address(),
            'country' => 'Ecuador',
            'state' => fake()->state(),
            'city' => fake()->city(),
            'phone' => fake()->numerify('09########'),
            'email' => fake()->unique()->companyEmail(),
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'inactive',
        ]);
    }
}
