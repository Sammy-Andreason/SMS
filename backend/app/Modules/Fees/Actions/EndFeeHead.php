<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Ends a head billed to one student (design 3.5, D9): $toMonth is the last month billed, included (a student who
 * leaves the hostel after June ends it at June). Only an open assignment is ended; the row stays, as the record of
 * the months it covered.
 *
 * Refused: an assignment already ended (`to_month`, `fees.enrolment.head_ended`); a month that is not a first of
 * month (`to_month`, `fees.enrolment.not_first_of_month`) or is before the assignment's first month (`to_month`,
 * `fees.enrolment.months_reversed`). Needs fees.enrolment.manage. The fee enrolment is locked FOR UPDATE while it
 * changes, and confirmed.
 */
final readonly class EndFeeHead
{
    use ChangesFeeEnrolment;

    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeEnrolmentHead $assignment, CarbonImmutable $toMonth): void
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::ENROLMENT)->userId;
        $toMonth = self::firstOfMonth($toMonth, 'to_month');

        Transactions::run(function () use ($assignment, $toMonth, $userId): void {
            $locked = self::lockFeeEnrolment(FeeEnrolment::query()->findOrFail($assignment->fee_enrolment_id));
            $row = FeeEnrolmentHead::query()->findOrFail($assignment->id);

            if ($row->to_month !== null) {
                throw new FieldError('to_month', 'fees.enrolment.head_ended');
            }
            if ($toMonth->lessThan($row->from_month)) {
                throw new FieldError('to_month', 'fees.enrolment.months_reversed');
            }

            $row->to_month = $toMonth;
            $row->save();
            self::confirm($locked, $userId);
        });

        $assignment->refresh();
    }
}
