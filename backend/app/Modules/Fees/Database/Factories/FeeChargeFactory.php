<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\People\Database\Factories\EnrolmentFactory;
use App\Modules\People\Models\Enrolment;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

/**
 * An ad hoc charge of Nu. 14,000 to a new enrolment's student, under a new head, covering no months, issued and due
 * on the day the enrolment joined. (A schedule charge, priced from the calendar, is GenerateDues' to make.)
 *
 * @extends Factory<FeeCharge>
 */
class FeeChargeFactory extends Factory
{
    protected $model = FeeCharge::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // The enrolment read once per charge, for its student and its joining day.
        $enrolments = [];
        $enrolment = function (array $attributes) use (&$enrolments): Enrolment {
            $id = is_string($attributes['enrolment_id']) ? $attributes['enrolment_id'] : throw new LogicException('enrolment_id is an id.');

            return $enrolments[$id] ??= Enrolment::query()->whereKey($id)->firstOrFail();
        };
        $joined = fn (array $attributes): string => $enrolment($attributes)->joined_on->toDateString();

        return [
            'enrolment_id' => fn (): string => EnrolmentFactory::new()->createOne()->id,
            'student_id' => fn (array $attributes): string => $enrolment($attributes)->student_id,
            'fee_head_id' => fn (): string => FeeHeadFactory::new()->createOne()->id,
            'source' => ChargeSource::AdHoc,
            'basis' => FeeBasis::AdHoc,
            'covers_from' => null,
            'covers_to' => null,
            'months' => null,
            'fee_plan_instalment_id' => null,
            'fee_schedule_line_id' => null,
            'unit_amount' => null,
            'amount' => Money::chhetrum(1_400_000),
            'issued_on' => $joined,
            'due_on' => $joined,
            'description' => 'A charge',
            'origin_type' => null,
            'origin_id' => null,
            'plan_discount_amount' => null,
            'plan_discount_rate' => null,
            'plan_discount_by' => null,
        ];
    }
}
