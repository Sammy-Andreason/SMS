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
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Settles the months a student was away when they were re-admitted before being settled (C11 M6, ruled on the
 * owner's behalf; D22): ReadmitStudent cleared the leaving day and no settlement marked anything, so the months
 * between the placements (Queries\LeaverCharges::aways(): for every gap, from the month after the one they are
 * charged through as they left, the month they left in or the end of its half-year as the school's leaver rule says,
 * pilot plan F3.2, to the month before the one they came back in; C12 review M4: a student who came back and left
 * again is settled for the earlier gap too) are still charged. Each charge covering any of them (LeaverCharges::awayCharges(),
 * none with a request waiting, none a re-issue dealt with for that return: owner decision D1) has those months' share
 * cancelled by amount, less what is already cancelled of them, within what is owed (LeaverSettlement::away(): nothing
 * paid moves), at once or as a request for the principal where
 * design 6.3 says so, each marked as a settlement of the months away (`leaving_from` to `leaving_to`, the day left
 * kept), so the re-admitted list never offers them for re-issue and the worklist no longer lists them. Nothing for a
 * gap whose return still has a settlement's marks to re-issue (LeaverCharges::reissueFirst(), phase review I1): the
 * re-issue goes first, so no fees once paid turn into credit when it charges the later months again.
 * fees.charge.adjust, with a reason.
 *
 * One transaction and SettleLeaver's lock sequence (CancelCharge::lockForSettlement(): the student FOR KEY SHARE, the
 * People enrolment FOR SHARE, every fee enrolment FOR UPDATE; then today's month and the numbers as each charge is
 * cancelled), each charge decided on its facts under them (CancelCharge::settleLocked()), so settling again does
 * nothing more. `fees.leaver.away_settled` (subject the fee enrolment) when anything was.
 *
 * Refused (`enrolment`, `fees.away.void`) for a void enrolment; (`enrolment`, `fees.away.none`) when it has no months
 * away; a blank reason (`reason`, `fees.away.reason_required`). Returns how many charges it
 * cancelled or asked to cancel.
 */
final readonly class SettleAwayMonths
{
    public const string AUDIT = 'fees.leaver.away_settled';

    public function __construct(private CurrentSchool $current, private CancelCharge $cancel, private AuditWriter $audit) {}

    public function handle(FeeEnrolment $fe, string $reason): int
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::CHARGE_ADJUST)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.away.reason_required'));

        return Transactions::run(function () use ($fe, $reason, $userId): int {
            $enrolment = CancelCharge::lockForSettlement(Enrolment::query()->findOrFail($fe->enrolment_id));
            if ($enrolment->status === EnrolmentStatus::Void) {
                throw new FieldError('enrolment', 'fees.away.void');
            }
            $aways = LeaverCharges::awaysOf($enrolment, $enrolment->placements()->get(), lock: true);
            if ($aways === []) {
                throw new FieldError('enrolment', 'fees.away.none');
            }

            $cancelled = 0;
            $requested = 0;
            foreach ($aways as $months) {
                // Its return still has a settlement's marks to re-issue: nothing until the re-issue (phase review I1).
                if (LeaverCharges::reissueFirst($enrolment, $months['back'])) {
                    continue;
                }
                $done = $this->cancel->settleEach(LeaverCharges::awayCharges($enrolment, $months['from'], $months['back'])->get(),
                    fn (FeeCharge $charge, ChargeFacts $facts): ?LeaverCancellation => LeaverSettlement::away($charge->id, $facts, $months['from'], $months['back']), $reason, $userId, $months['left']);
                $cancelled += $done['cancelled'];
                $requested += $done['requested'];
            }

            if ($cancelled + $requested > 0) {
                $this->audit->record(self::AUDIT, $fe, after: ['away' => array_map(fn (array $months): array => ['left_on' => $months['left']->toDateString(), 'from' => $months['from']->toDateString(), 'back' => $months['back']->toDateString()], $aways), 'cancelled' => $cancelled, 'requested' => $requested], reason: $reason);
            }

            return $cancelled + $requested;
        });
    }
}
