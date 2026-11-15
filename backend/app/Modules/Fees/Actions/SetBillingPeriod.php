<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Queries\FeeMonths;
use App\Modules\Fees\Support\FeeEnrolmentMonths;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Sets the months a student is billed and what was agreed (design 3.5, D7): from $from (a first of month) to the
 * month of $to (any day of the last month billed; stored as its last day), named $kind. A term-only student is
 * charged only for that term's months; not_billed keeps the fee enrolment, for locking and opening arrears, and
 * generation charges it nothing (R5). The kind names the months, it does not choose them: the screen offers the
 * months a kind usually means and the office confirms them. When the period now starts before the first plan row,
 * that row moves back to the new start, so every billed month has a plan in force.
 *
 * Refused: a start that is not a first of month (`from`, `fees.enrolment.not_first_of_month`); an end before the
 * start (`to`, `fees.enrolment.period_reversed`); a start before the first month the enrolment may be billed: the
 * year's first fee month, the month the student joined, the fees start month (`from`,
 * `fees.enrolment.before_earliest`, D53); an end after the year's last fee month (`to`,
 * `fees.enrolment.after_year`). Needs fees.enrolment.manage. The fee enrolment is locked FOR UPDATE while it changes,
 * and confirmed.
 */
final readonly class SetBillingPeriod
{
    use ChangesFeeEnrolment;

    public function __construct(private CurrentSchool $current, private Settings $settings) {}

    public function handle(FeeEnrolment $fe, PeriodKind $kind, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::ENROLMENT)->userId;
        $from = self::firstOfMonth($from, 'from');
        $to = $to->startOfMonth();
        if ($to->lessThan($from)) {
            throw new FieldError('to', 'fees.enrolment.period_reversed');
        }

        Transactions::run(function () use ($fe, $kind, $from, $to, $userId): void {
            $locked = self::lockFeeEnrolment($fe);
            $enrolment = Enrolment::query()->findOrFail($locked->enrolment_id);
            $feeMonths = FeeMonths::forYear(AcademicYear::query()->findOrFail($enrolment->academic_year_id));
            if ($feeMonths === []) {
                throw new FieldError('calendar', 'fees.calendar.missing');
            }
            $start = $this->settings->dateOrNull(FeesStartState::START_MONTH) ?? throw new FieldError('form', 'fees.start.not_started');
            $months = FeeEnrolmentMonths::of($enrolment, $feeMonths, $start);

            if ($from->lessThan($months->earliest)) {
                throw new FieldError('from', 'fees.enrolment.before_earliest');
            }
            if ($to->greaterThan($months->last)) {
                throw new FieldError('to', 'fees.enrolment.after_year');
            }

            $first = FeeEnrolmentPlan::query()->where('fee_enrolment_id', $locked->id)->orderBy('effective_from')->first();
            if ($first !== null && $first->effective_from->greaterThan($from)) {
                $first->effective_from = $from;
                $first->save();
            }

            $locked->fill(['billing_from' => $from->toDateString(), 'billing_to' => $to->endOfMonth()->toDateString(), 'period_kind' => $kind]);
            self::confirm($locked, $userId);
        });

        $fe->refresh();
    }
}
