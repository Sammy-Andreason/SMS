<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A cancellation of Nu. 1,000 on a new charge (FeeChargeFactory's Nu. 14,000) of a new fee enrolment's enrolment,
 * effective the day the charge was issued, by a new user. (A concession is dues generation's to write.)
 *
 * @extends Factory<FeeChargeAdjustment>
 */
class FeeChargeAdjustmentFactory extends Factory
{
    protected $model = FeeChargeAdjustment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // The charge's enrolment has a fee enrolment: the database refuses an adjustment otherwise.
            'fee_charge_id' => fn (): string => FeeChargeFactory::new()->createOne(['enrolment_id' => FeeEnrolmentFactory::new()->createOne()->enrolment_id])->id,
            'kind' => AdjustmentKind::Cancellation,
            'amount' => Money::ngultrum(1_000),
            'effective_on' => fn (array $attributes): string => FeeCharge::query()->whereKey($attributes['fee_charge_id'])->firstOrFail()->issued_on->toDateString(),
            'reason' => 'Charged in error',
            'fee_concession_id' => null,
            'fee_adjustment_request_id' => null,
            'reverses_adjustment_id' => null,
            'by_user_id' => fn (): string => User::factory()->createOne()->id,
        ];
    }
}
