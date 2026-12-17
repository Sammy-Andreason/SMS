<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeChargeReissue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new charge (FeeChargeFactory's) dealt with by a re-issue for a return in July 2026. (A real one is
 * ReissueCancelledMonths' to write.)
 *
 * @extends Factory<FeeChargeReissue>
 */
class FeeChargeReissueFactory extends Factory
{
    protected $model = FeeChargeReissue::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_charge_id' => fn (): string => FeeChargeFactory::new()->createOne()->id,
            'back_month' => '2026-07-01',
        ];
    }
}
