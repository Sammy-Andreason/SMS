<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The monthly plan, with no discount (taken at issue: no pay-by days), in a new draft version.
 *
 * @extends Factory<FeeSchedulePlanTerm>
 */
class FeeSchedulePlanTermFactory extends Factory
{
    protected $model = FeeSchedulePlanTerm::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_schedule_version_id' => fn (): string => FeeScheduleVersionFactory::new()->createOne()->id,
            'plan' => FeePlan::Monthly,
            'discount_rate' => '0',
            'pay_by_days' => null,
        ];
    }
}
