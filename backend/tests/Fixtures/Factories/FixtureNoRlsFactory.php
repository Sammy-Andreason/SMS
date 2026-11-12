<?php

declare(strict_types=1);

namespace Tests\Fixtures\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Tests\Fixtures\Models\FixtureNoRls;

/**
 * @extends Factory<FixtureNoRls>
 */
class FixtureNoRlsFactory extends Factory
{
    protected $model = FixtureNoRls::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [];
    }
}
