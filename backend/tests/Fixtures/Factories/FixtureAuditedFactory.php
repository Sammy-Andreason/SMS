<?php

declare(strict_types=1);

namespace Tests\Fixtures\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Tests\Fixtures\Models\FixtureAudited;

/**
 * @extends Factory<FixtureAudited>
 */
class FixtureAuditedFactory extends Factory
{
    protected $model = FixtureAudited::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => fake()->word(), 'status' => 'open'];
    }
}
