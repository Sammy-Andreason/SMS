<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\Models\FeeHead;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Bills a head to this student only (design 3.5, D9: Hostel, Mess), from $fromMonth and, when $toMonth is given, to
 * that month (included); billed with the student's plan. Only a head that applies to selected students; one
 * assignment of a head at a time, never overlapping another of the same head (the exclusion constraint is the
 * backstop).
 *
 * Refused: a head that applies to all (`fee_head_id`, `fees.enrolment.head_applies_to_all`) or is archived
 * (`fee_head_id`, `fees.enrolment.head_archived`); a month that is not a first of month (`from_month` or `to_month`,
 * `fees.enrolment.not_first_of_month`); a from month outside the billing period (`from_month`,
 * `fees.enrolment.month_not_billed`); an end before the start (`to_month`, `fees.enrolment.months_reversed`); months
 * that overlap an assignment of the same head (`from_month`, `fees.enrolment.head_overlaps`). Needs
 * fees.enrolment.manage. The fee enrolment is locked FOR UPDATE while it changes, and confirmed.
 */
final readonly class AssignFeeHead
{
    use ChangesFeeEnrolment;

    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeEnrolment $fe, FeeHead $head, CarbonImmutable $fromMonth, ?CarbonImmutable $toMonth = null): FeeEnrolmentHead
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::ENROLMENT)->userId;
        $fromMonth = self::firstOfMonth($fromMonth, 'from_month');
        $toMonth = $toMonth === null ? null : self::firstOfMonth($toMonth, 'to_month');
        if ($toMonth !== null && $toMonth->lessThan($fromMonth)) {
            throw new FieldError('to_month', 'fees.enrolment.months_reversed');
        }

        return Transactions::run(function () use ($fe, $head, $fromMonth, $toMonth, $userId): FeeEnrolmentHead {
            $locked = self::lockFeeEnrolment($fe);
            $head = FeeHead::query()->findOrFail($head->id);

            if ($head->applies_to !== FeeAppliesTo::Selected) {
                throw new FieldError('fee_head_id', 'fees.enrolment.head_applies_to_all');
            }
            if ($head->archived_at !== null) {
                throw new FieldError('fee_head_id', 'fees.enrolment.head_archived');
            }
            if (! $locked->bills($fromMonth)) {
                throw new FieldError('from_month', 'fees.enrolment.month_not_billed');
            }

            $overlaps = FeeEnrolmentHead::query()->where('fee_enrolment_id', $locked->id)->where('fee_head_id', $head->id)
                ->where(fn ($q) => $q->whereNull('to_month')->orWhere('to_month', '>=', $fromMonth->toDateString()))
                ->when($toMonth !== null, fn ($q) => $q->where('from_month', '<=', $toMonth?->toDateString()))
                ->exists();
            if ($overlaps) {
                throw new FieldError('from_month', 'fees.enrolment.head_overlaps');
            }

            $assignment = FeeEnrolmentHead::query()->create([
                'fee_enrolment_id' => $locked->id,
                'fee_head_id' => $head->id,
                'from_month' => $fromMonth->toDateString(),
                'to_month' => $toMonth?->toDateString(),
            ]);
            self::confirm($locked, $userId);

            return $assignment;
        });
    }
}
