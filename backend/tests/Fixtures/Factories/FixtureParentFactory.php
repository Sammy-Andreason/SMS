<?php

declare(strict_types=1);

namespace Tests\Fixtures\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Tests\Fixtures\Models\FixtureParent;

/**
 * @extends Factory<FixtureParent>
 */
class FixtureParentFactory extends Factory
{
    protected $model = FixtureParent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => fake()->word(), 'status' => 'open'];
    }
}
