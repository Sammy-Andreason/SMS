<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Posting\ChargeWrittenOff;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\SchoolClock;

/**
 * Writes off what an approved write-off request asks (design 3.6, D26), under ApproveAdjustmentRequest's transaction
 * and locks (the student, their fee enrolments, the request): refused as stale (`decision`, `fees.adjustment.stale`)
 * when it is more than is still owed now (a payment may have come since the request; a charge with a plan discount in
 * force owes nothing, so the family keeps it: ruling C-17); else today's month locked, a `write_off` adjustment naming the request, P5 (`fees.bad_debts`) dated today, and `fees.writeoff.approved`.
 * apply() is public and needs only a transaction, so it asks for fees.writeoff.approve itself and writes only a
 * request already approved (`decision`, `fees.adjustment.not_approved`) (C10a N1).
 */
final readonly class WriteOffCharge
{
    public const string AUDIT = 'fees.writeoff.approved';

    public function __construct(private SchoolClock $clock, private Periods $periods, private Poster $poster, private AuditWriter $audit, private SettlePlanDiscount $discounts) {}

    public function apply(FeeAdjustmentRequest $request, string $userId): FeeChargeAdjustment
    {
        Transactions::requireTransaction('WriteOffCharge::apply()');
        AccessContext::require(FeesPermission::WRITEOFF_APPROVE);
        if ($request->status !== AdjustmentRequestStatus::Approved) {
            throw new FieldError('decision', 'fees.adjustment.not_approved');
        }
        $charge = $request->charge;
        $today = CalendarDay::of($this->clock->today());
        $this->periods->lockOpen($today);
        // The request is checked against what is owed first (ruling C-17, overturning R185): a plan discount is in
        // force only on a charge settled in full, so such a charge owes nothing and any request on it is stale; the
        // family that paid in time keeps its discount. The take-back stays behind the check as a guard: the
        // write-off ends the offer (R31), and a discount in force could only meet it if that invariant broke.
        if ($request->amount->compare(Outstanding::ofCharge($charge)) > 0) {
            throw new FieldError('decision', 'fees.adjustment.stale');
        }
        $this->discounts->takeBackOn($charge->id, $today, $userId);
        $writeOff = FeeChargeAdjustment::record($charge->id, AdjustmentKind::WriteOff, $request->amount, $today, $request->reason, $userId, request: $request);
        $this->poster->post(ChargeWrittenOff::request($writeOff->id, $charge->student_id, $request->amount, $today, (string) __('fees.writeoff.journal', ['charge' => $charge->description])));
        $this->audit->record(self::AUDIT, $charge, after: ['amount' => $request->amount->chhetrum, 'request_id' => $request->id], reason: $request->reason);

        return $writeOff;
    }
}
