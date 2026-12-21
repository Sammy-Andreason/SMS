<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\LeaverCancellation;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Settles a leaver's fees (D22, design 4.3, O13): of the fee enrolment's charges covering months after the month the
 * student is charged through (Queries\LeaverCharges::toSettle(): plan charges and ad hoc covers, never a once charge,
 * none with a request waiting; the month they left, or under `fees.leaver.charged_through` half_year the last month of
 * the half-year they left in, pilot plan F3.1, Queries\LeaverCharges::chargedThrough(); the settlement's mark, its
 * request and the audit keep the day they left), the unpaid part of the later months is cancelled (LeaverSettlement; a month paid in part has its
 * unpaid part cancelled by amount, review I5), at once or as a request for the principal where design 6.3 says so
 * (part paid, or past its issue month: usually so for a leaver), each marked as a settlement from its first month
 * (review I3). fees.charge.adjust, with a reason. Advance held, by a refund or not (C10b), is neither applied nor
 * released: only unpaid months are cancelled, so nothing paid moves.
 *
 * One transaction and one lock sequence (review I2, carry 8; CancelCharge::lockForSettlement()): the student FOR KEY
 * SHARE, the People enrolment FOR SHARE (its status and leaving day are read under it, so a re-admission waits), every
 * fee enrolment of the student FOR UPDATE, then today's month and the numbers as each charge is cancelled. Each charge
 * is decided under those locks on its facts as they are then (CancelCharge::settleLocked()), so a payment or another
 * settlement that committed first is seen: a paid month is not cancelled, a settled one not again. Settling again does
 * nothing more. `fees.leaver.settled` (subject the fee enrolment: the leaving day, how many cancelled at once and how
 * many asked for) is written in the same transaction, when anything was.
 *
 * Refused (`enrolment`, `fees.leaver.not_left`) unless the enrolment is left, or active with a leaving day recorded in
 * advance (settled from the moment the day is recorded: LeaverCharges::leavingDay(); any other has no leaving month);
 * a blank reason (`reason`, `fees.leaver.reason_required`). Returns how many charges it cancelled or asked to cancel,
 * and how many cancellations of a settlement for an earlier day it undid first (ReissueCancelledMonths::unsettle():
 * the leaving day was recorded in advance and changed since).
 */
final readonly class SettleLeaver
{
    public const string AUDIT = 'fees.leaver.settled';

    public function __construct(private CurrentSchool $current, private CancelCharge $cancel, private AuditWriter $audit, private ReissueCancelledMonths $reissue) {}

    public function handle(FeeEnrolment $fe, string $reason): int
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::CHARGE_ADJUST)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.leaver.reason_required'));

        return Transactions::run(function () use ($fe, $reason, $userId): int {
            $enrolment = CancelCharge::lockForSettlement(Enrolment::query()->findOrFail($fe->enrolment_id));
            $leftOn = LeaverCharges::leavingDay($enrolment);
            if ($leftOn === null) {
                throw new FieldError('enrolment', 'fees.leaver.not_left');
            }
            $left = CarbonImmutable::parse($leftOn->toDateString());
            // A settlement made for an earlier leaving day (one recorded in advance, then changed) is undone first, so
            // the months are settled once, for the day that stands.
            $undone = $this->reissue->unsettle($fe, $enrolment, $reason, $userId);
            // The months are bounded by the day they are charged through (pilot plan F3.1: the leaving day, or the end
            // of its half-year); the mark, the request and the audit keep the day they left.
            $through = LeaverCharges::chargedThrough($enrolment, lock: true) ?? $left;

            ['cancelled' => $cancelled, 'requested' => $requested] = $this->cancel->settleEach(LeaverCharges::toSettle($enrolment, $through)->get(),
                fn (FeeCharge $charge, ChargeFacts $facts): ?LeaverCancellation => LeaverSettlement::forCharge($charge->id, $facts, $through), $reason, $userId, $left);

            if ($cancelled + $requested > 0) {
                $this->audit->record(self::AUDIT, $fe, after: ['left_on' => $left->toDateString(), 'cancelled' => $cancelled, 'requested' => $requested], reason: $reason);
            }

            return $cancelled + $requested + $undone;
        });
    }
}
