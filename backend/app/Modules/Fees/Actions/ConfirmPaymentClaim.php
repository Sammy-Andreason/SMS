<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Queries\ClaimJournal;
use App\Modules\Fees\Support\ClaimCheck;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Str;

/**
 * Accounts confirm a parent's payment proof (F5; P17 to P19, P22): the claim becomes a payment recorded by
 * RecordPayment itself, as the web form records one, and the child's guardians are told.
 *
 * Needs `fees.claim.verify`, and RecordPayment needs `fees.payment.record` (N4). A claim sent by a guardian record the
 * clerk is bound to is refused (`form|fees.claim.own`, ClaimCheck::checker): it is checked by someone else.
 *
 * In one transaction (a savepoint inside the caller's):
 *  1. the claim's row FOR UPDATE, before anything RecordPayment locks (lock order step 0); a claim no longer waiting
 *     is refused (`form|fees.claim.not_waiting`). This lock, not a form id, stops a second confirm (P18). Its journal
 *     number standing on a payment into another account is refused here too (`bank_ref|fees.claim.journal_used_elsewhere`,
 *     ClaimJournal::standingElsewhere; P81, P82), since RecordPayment refuses a repeat into the same account only;
 *  2. RecordPayment with the claim's facts (P17): the paid date as the bank's date, its method, the clerk's account,
 *     its journal number as typed, no payer name and no note, one line for the child with no split (the oldest dues
 *     first, the rest held as advance), and the clerk's "post on today's date instead" after a closed-month refusal.
 *     A new payment id each attempt. Every refusal of RecordPayment passes up unchanged, and the claim stays waiting;
 *  3. the claim confirmed as that payment, checked by the clerk now (audited `fees.claim.confirmed` by Auditable);
 *  4. each current guardian of the child told (`fees.claim_confirmed`), not the student.
 * The caller stores the receipt after the commit (RenderReceipt::handle), as the web form does.
 */
final readonly class ConfirmPaymentClaim
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private RecordPayment $record,
        private ClaimCheck $check,
    ) {}

    public function handle(FeePaymentClaim $claim, string $depositAccountId, bool $postOnToday = false): FeePayment
    {
        $this->current->require();
        $userId = $this->check->checker($claim, FeesPermission::CLAIM_VERIFY);

        return Transactions::run(function () use ($claim, $depositAccountId, $postOnToday, $userId): FeePayment {
            $row = $this->check->lockWaiting($claim);
            self::refuseUsedElsewhere($row, $depositAccountId);

            $payment = $this->record->handle(new RecordPaymentInput(
                id: (string) Str::uuid7(),
                receivedOn: $row->paid_on,
                method: $row->method,
                depositAccountId: $depositAccountId,
                bankRef: $row->journal_number,
                payerName: null,
                note: null,
                lines: [new PaymentLineInput($row->student_id, $row->amount)],
                postOnToday: $postOnToday,
            ));

            $row->forceFill([
                'status' => ClaimStatus::Confirmed,
                'fee_payment_id' => $payment->id,
                'checked_by_user_id' => $userId,
                'checked_at' => $this->clock->now(),
            ])->save();

            $this->check->tell($row, 'fees.claim_confirmed',
                __('fees.notice.claim_confirmed.title'),
                __('fees.notice.claim_confirmed.body', ['amount' => $row->amount->format(), 'name' => $row->student->first_name, 'receipt' => $payment->receipt_no]),
                __('fees.notice.claim_confirmed.subject'));

            return $payment;
        });
    }

    /**
     * Refuses $claim's journal number while a standing payment into another account than $accountId holds it
     * (ClaimJournal::standingElsewhere), naming that payment's receipt and bank date to the clerk (N5: the clerk's side
     * may). Asked under the claim's lock. An account that is no id is left for RecordPayment to refuse.
     */
    private static function refuseUsedElsewhere(FeePaymentClaim $claim, string $accountId): void
    {
        $first = Str::isUuid($accountId) ? ClaimJournal::standingElsewhere($claim->journal_key, $accountId) : null;
        if ($first !== null) {
            throw new FieldError('bank_ref', 'fees.claim.journal_used_elsewhere', [
                'receipt' => $first->receipt_no,
                'date' => $first->received_on->format('j M Y'),
            ]);
        }
    }
}
