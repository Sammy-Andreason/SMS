<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\Actions\Concerns\DecidesConcession;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Ends an approved concession with $lastMonth (a first of month, included), with a reason (design 6.4): charges made
 * for later months no longer carry it; one already issued keeps its adjustment (D13). Only shortens it: the end is
 * on or after its start, and not after an end it already has. With no $lastMonth it ends before its first month (one
 * approved by mistake): kept, ended, `to_month` the month before `from_month`, so it never applies; refused once a
 * charge carries it (`to_month`, `fees.concession.already_applied`: it did apply, so it ends at one of its months).
 * Refused: a blank reason (`reason`,
 * `fees.concession.end_reason_required`); a month not a first of month (`to_month`, `fees.enrolment.not_first_of_month`);
 * one not approved (`to_month`, `fees.concession.not_approved`); an end before its start or after its end
 * (`to_month`, `fees.concession.end_out_of_range`). Needs fees.concession.manage. In one transaction under its locks
 * (Concerns\DecidesConcession). Auditable writes `fees.concession.ended`, with the reason.
 */
final readonly class EndConcession
{
    use ChangesFeeEnrolment, DecidesConcession;

    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeConcession $concession, ?CarbonImmutable $lastMonth, ?string $reason): FeeConcession
    {
        $this->current->require();
        AccessContext::require(FeesPermission::CONCESSION_MANAGE);
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.concession.end_reason_required'));
        $lastMonth = $lastMonth === null ? null : self::firstOfMonth($lastMonth, 'to_month');

        return Transactions::run(function () use ($concession, $lastMonth, $reason): FeeConcession {
            $locked = self::lockConcession($concession, ConcessionStatus::Approved, new FieldError('to_month', 'fees.concession.not_approved'));
            if ($lastMonth !== null && ($lastMonth->lessThan($locked->from_month) || ($locked->to_month !== null && $lastMonth->greaterThan($locked->to_month)))) {
                throw new FieldError('to_month', 'fees.concession.end_out_of_range');
            }
            // Read under the fee enrolment's lock, which every dues run that would apply it holds.
            if ($lastMonth === null && $locked->hasBeenApplied()) {
                throw new FieldError('to_month', 'fees.concession.already_applied');
            }
            $end = $lastMonth ?? $locked->from_month->subMonth();

            $locked->fill(['to_month' => $end->toDateString(), 'status' => ConcessionStatus::Ended])->withAuditReason($reason)->save();

            return $locked;
        });
    }
}
