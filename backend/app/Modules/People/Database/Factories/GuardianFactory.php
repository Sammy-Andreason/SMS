<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Guardian>
 */
class GuardianFactory extends Factory
{
    protected $model = Guardian::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => null,
            'phone' => null,
        ];
    }

    /**
     * A parent: the guardian of a student of the current school, by a current link. Only such a guardian holds the
     * parent role there (SchoolAccess, ParentRoleSource).
     */
    public function withChild(): static
    {
        return $this->afterCreating(function (Guardian $guardian): void {
            GuardianStudent::factory()->create(['guardian_id' => $guardian->id]);
        });
    }
}
