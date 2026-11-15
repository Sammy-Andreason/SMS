<?php

declare(strict_types=1);

namespace Tests\Fixtures\Factories;

use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Tests\Fixtures\Models\FixtureVoucher;

/**
 * @extends Factory<FixtureVoucher>
 */
class FixtureVoucherFactory extends Factory
{
    protected $model = FixtureVoucher::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['description' => fake()->sentence(3), 'amount' => Money::ngultrum(fake()->numberBetween(1, 50_000))];
    }
}
