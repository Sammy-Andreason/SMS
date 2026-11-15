<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new plan head for selected students, assigned to a new fee enrolment from its first billed month, open.
 *
 * @extends Factory<FeeEnrolmentHead>
 */
class FeeEnrolmentHeadFactory extends Factory
{
    protected $model = FeeEnrolmentHead::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_enrolment_id' => fn (): string => FeeEnrolmentFactory::new()->createOne()->id,
            'fee_head_id' => fn (): string => FeeHeadFactory::new()->createOne(['basis' => FeeBasis::Plan, 'applies_to' => FeeAppliesTo::Selected])->id,
            'from_month' => fn (array $attributes): string => FeeEnrolment::query()->whereKey($attributes['fee_enrolment_id'])->firstOrFail()->billing_from->toDateString(),
            'to_month' => null,
        ];
    }
}
