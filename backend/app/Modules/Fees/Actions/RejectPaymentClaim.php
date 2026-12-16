<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Queries\ClaimJournal;
use App\Modules\Fees\Support\ClaimCheck;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * Accounts reject a parent's payment proof that does not match the bank (F5; P20, P36): with a reason the parent
 * reads. Needs `fees.claim.verify` only (P19); a claim sent by a guardian record the clerk is bound to is refused
 * (`form|fees.claim.own`). The reason is 3 to 500 characters once trimmed (`reason|fees.claim.reason_required`).
 * In one transaction: the claim's row locked and still waiting (`form|fees.claim.not_waiting`), then rejected,
 * checked by the clerk now (audited `fees.claim.rejected` by Auditable), and each current guardian of the child
 * told (`fees.claim_rejected`). Its journal number is free again: the waiting claims' index no longer holds it, so
 * the family can send the corrected claim. When the number already stands on a payment for the child
 * (ClaimJournal::recordedFor: the office recorded it while the proof waited), the family is told it is recorded, with
 * the child's amount on that receipt and the clerk's reason, and not to send it again (Phase F review I2, P105; m1,
 * P124); the claim is rejected all the same, and keeps that payment as `recorded_payment_id` (m2, P123).
 */
final readonly class RejectPaymentClaim
{
    public const int MIN_REASON = 3;

    public const int MAX_REASON = 500;

    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private ClaimCheck $check) {}

    public function handle(FeePaymentClaim $claim, string $reason): void
    {
        $this->current->require();
        $userId = $this->check->checker($claim, FeesPermission::CLAIM_VERIFY);

        $required = new FieldError('reason', 'fees.claim.reason_required');
        $reason = FieldInput::requiredText($reason, $required, self::MAX_REASON);
        if (mb_strlen($reason) < self::MIN_REASON) {
            throw $required;
        }

        Transactions::run(function () use ($claim, $reason, $userId): void {
            $row = $this->check->lockWaiting($claim);
            // Asked before the save: a checked claim never changes again (its freeze trigger).
            $recorded = ClaimJournal::recordedFor($row->journal_key, $row->student_id);

            $row->forceFill([
                'status' => ClaimStatus::Rejected,
                'reject_reason' => $reason,
                'recorded_payment_id' => $recorded?->id,
                'checked_by_user_id' => $userId,
                'checked_at' => $this->clock->now(),
            ])->save();

            $values = ['journal' => $row->journal_number, 'name' => $row->student->first_name, 'reason' => self::sentence($reason)];
            if ($recorded !== null) {
                // The child's own line of it (one per child; P123), never the claimed amount or the payment's whole,
                // which may cover another family's child.
                $line = $recorded->lines()->where('student_id', $row->student_id)->sole();
                $this->check->tell($row, 'fees.claim_rejected',
                    __('fees.notice.claim_recorded.title'),
                    __('fees.notice.claim_recorded.body', $values + ['amount' => $line->amount->format(), 'receipt' => $recorded->receipt_no]),
                    __('fees.notice.claim_recorded.subject'));

                return;
            }

            $this->check->tell($row, 'fees.claim_rejected',
                __('fees.notice.claim_rejected.title'),
                __('fees.notice.claim_rejected.body', $values + ['amount' => $row->amount->format()]),
                __('fees.notice.claim_rejected.subject'));
        });
    }

    /**
     * $reason as the notice shows it: the notice goes on with "Check the journal number...", so a reason the clerk
     * ended without a full stop, question or exclamation mark gets a full stop (F5-m1). The reason kept is as typed.
     */
    private static function sentence(string $reason): string
    {
        return preg_match('/[.!?]\z/u', $reason) === 1 ? $reason : $reason.'.';
    }
}
