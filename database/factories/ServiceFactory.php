<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Service>
 */
class ServiceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'name' => fake()->words(2, true),
            'description' => fake()->sentence(),
            'price' => fake()->randomFloat(2, 10, 150),
            'duration_minutes' => fake()->randomElement([15, 20, 30, 45, 60]),
            'status' => 'active',
        ];
    }

    /** @param array<int, Branch> $branches */
    public function withBranches(array $branches): static
    {
        foreach ($branches as $branch) {
            if (! $branch instanceof Branch
                || (int) $branch->clinic_id !== (int) ($branches[0]->clinic_id ?? null)
                || $branch->status !== 'active') {
                throw new \InvalidArgumentException('Service branches must be active and belong to one Clinic.');
            }
        }

        return $this->afterCreating(function (Service $service) use ($branches) {
            foreach ($branches as $branch) {
                if ((int) $branch->clinic_id !== (int) $service->clinic_id) {
                    throw new \InvalidArgumentException('Service branch must belong to the same Clinic.');
                }
            }
            foreach ($branches as $branch) {
                if (! $service->branches()->whereKey($branch->id)->exists()) {
                    $service->branches()->attach($branch->id, ['clinic_id' => $service->clinic_id]);
                }
            }
        });
    }
}
