<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\LocksStudentFees;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SameDayRule;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Voids a security deposit (pilot plan B2.2b; spec 4.1: "as fee payments, D20, unless a release has used it"), with a
 * reason, in one transaction: its journal (P24, or an opening deposit's P25: `fees.deposit`, its id, `recorded`)
 * reversed under `voided` by Poster::reverseSource(), landing on the deposit's entry date while that month is open
 * when the lock is taken, else today (design 3.14); then the three void columns set together (`void_complete`), and
 * `fees.deposit.voided` written with the reason. The DEP- number is kept (its receipt prints marked VOID,
 * Documents\DepositReceiptPdf); the bank journal number is free again (the unique index and the reference checks
 * leave voided deposits out).
 *
 * Who (D20, allows()): on the school day it was recorded, fees.deposit.record (the accountant who noticed a typing
 * mistake at once); otherwise, or for anyone without that, fees.deposit.approve (the principal). Refused: a blank
 * reason (`reason`, `fees.deposit.void.reason_required`); a deposit voided already (`deposit`,
 * `fees.deposit.void.already_voided`); and one the student's releases have used (`deposit`, `fees.deposit.void.released`:
 * what the student would hold after the void is less than their releases requested, approved or paid hold, which
 * DepositsHeld::available() takes off once releases exist, B2.4b; the trigger `fee_deposits_held` is the backstop).
 * Both are found under the locks.
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, every fee enrolment of theirs FOR UPDATE (step 4: a release
 * of the student waits here), the deposit FOR UPDATE (step 6), its bank journal number's lock when it is no cheque's
 * (step 6a: a new deposit or fee payment of another student with that number waits, then sees it freed), then the
 * Poster's: the reversal's month (step 7) before the journal number.
 */
final readonly class VoidDeposit
{
    use LocksStudentFees;

    public const string AUDIT = 'fees.deposit.voided';

    /** The source event of the reversal a void posts. */
    public const string EVENT = 'voided';

    public function __construct(private CurrentSchool $current, private SameDayRule $sameDay, private Poster $poster, private AuditWriter $audit) {}

    /** Whether the signed-in user may void $deposit now (D20): the screen asks this before it offers Void. */
    public function allows(FeeDeposit $deposit): bool
    {
        return AccessContext::currentCan($this->permissionFor($deposit));
    }

    public function handle(FeeDeposit $deposit, string $reason): void
    {
        $schoolId = $this->current->require()->id;
        $userId = AccessContext::require($this->permissionFor($deposit))->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.deposit.void.reason_required'));

        Transactions::run(function () use ($deposit, $reason, $userId, $schoolId): void {
            // A deposit's student never changes (the row is frozen), so it is read before the locks.
            self::lockStudentRows($deposit->student_id);
            $locked = FeeDeposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($locked->voided_at !== null) {
                throw new FieldError('deposit', 'fees.deposit.void.already_voided');
            }
            if (DepositsHeld::available($locked->student_id)->compare($locked->amount) < 0) {
                throw new FieldError('deposit', 'fees.deposit.void.released');
            }
            if ($locked->bank_ref_key !== null && $locked->deposit_account_id !== null && $locked->method !== PaymentMethod::Cheque) {
                FeeEnrolmentLocks::bankReference($schoolId, $locked->deposit_account_id, $locked->bank_ref_key);
            }

            $reversal = $this->poster->reverseSource(DepositReceived::SOURCE_TYPE, $locked->id, DepositReceived::EVENT, $reason, self::EVENT);
            $locked->markVoided($userId, $reason)->save();
            $this->audit->record(self::AUDIT, $locked, after: [
                'receipt_no' => $locked->receipt_no, 'student_id' => $locked->student_id, 'amount' => $locked->amount->chhetrum, 'reversed_on' => $reversal->entryDate->toDateString(),
            ], reason: $reason);
            $deposit->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** fees.deposit.record on the school day $deposit was recorded, for one who has it; fees.deposit.approve otherwise. */
    private function permissionFor(FeeDeposit $deposit): string
    {
        return $this->sameDay->permission($deposit->recorded_at, FeesPermission::DEPOSIT_RECORD, FeesPermission::DEPOSIT_APPROVE);
    }
}
