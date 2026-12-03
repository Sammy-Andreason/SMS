<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\People\Database\Factories\EnrolmentFactory;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Nu. 1,000 of a new payment line, at receipt, to a new charge of the line's student (FeeChargeFactory's Nu. 14,000,
 * of an enrolment with a fee enrolment: the database refuses an allocation otherwise), allocated the day the charge
 * was issued, by a new user.
 *
 * @extends Factory<FeeAllocation>
 */
class FeeAllocationFactory extends Factory
{
    protected $model = FeeAllocation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_payment_line_id' => fn (): string => FeePaymentLineFactory::new()->createOne()->id,
            'fee_charge_id' => function (array $attributes): string {
                $studentId = FeePaymentLine::query()->whereKey($attributes['fee_payment_line_id'])->firstOrFail()->student_id;
                $feeEnrolment = FeeEnrolmentFactory::new()->createOne(['enrolment_id' => EnrolmentFactory::new()->createOne(['student_id' => $studentId])->id]);

                return FeeChargeFactory::new()->createOne(['enrolment_id' => $feeEnrolment->enrolment_id])->id;
            },
            'amount' => Money::ngultrum(1_000),
            'allocated_on' => fn (array $attributes): string => FeeCharge::query()->whereKey($attributes['fee_charge_id'])->firstOrFail()->issued_on->toDateString(),
            'at_receipt' => true,
            'releases_allocation_id' => null,
            'by_user_id' => fn (): string => User::factory()->createOne()->id,
        ];
    }
}
