<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Monthly from a new fee enrolment's first billed month.
 *
 * @extends Factory<FeeEnrolmentPlan>
 */
class FeeEnrolmentPlanFactory extends Factory
{
    protected $model = FeeEnrolmentPlan::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_enrolment_id' => fn (): string => FeeEnrolmentFactory::new()->createOne()->id,
            'plan' => FeePlan::Monthly,
            'effective_from' => fn (array $attributes): string => FeeEnrolment::query()->whereKey($attributes['fee_enrolment_id'])->firstOrFail()->billing_from->toDateString(),
        ];
    }
}
