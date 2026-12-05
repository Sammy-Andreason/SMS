<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Payables\Actions\Concerns\LocksBills;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\BillPaymentAllocation;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Voids a payment to a supplier (design 3.14, 5.2; plan E3, A4; D20, ruling 4: as a fee payment), with a reason, in one
 * transaction: its P13 journal reversed under `voided`, then the three void columns set together (the `void_complete`
 * CHECK), and `payables.bill_payment.voided` written with the reason. Its allocations stay (insert-only) and stop
 * counting, since their payment no longer stands (BillReads::paidOn()), so its bills are owed again. The voucher number
 * is kept.
 *
 * Who (D20, allows(), the rule Fees' VoidPayment keeps for a fee payment): on the school day it was recorded
 * (`recorded_at` in the school's time zone), payables.bill.pay (the accountant who noticed a mistake at once);
 * otherwise, or for anyone without that, payables.bill.approve (the principal). The reason is required
 * (`reason|payables.payment.void.reason_required`), and a payment is voided once
 * (`payment|payables.payment.void.already_voided`, found under the lock), and not while its supplier is archived
 * (`payment|payables.payment.void.supplier_archived`: the bills would be owed again to a supplier the pay screen no
 * longer offers, and E2a keeps an archived supplier owed nothing; restore them first). allows() asks both.
 *
 * The reversal is dated by the rule (design 3.14, as VoidPayment): the original's entry date while its month is open,
 * else today; today's month closed too is `entry_date|ledger.period_closed`. Locks (Concerns\LocksBills, the payables
 * lock order): the supplier FOR UPDATE, the bills it paid FOR UPDATE in id order, the payment FOR UPDATE, the
 * reversal's month, then the Poster's.
 */
final readonly class VoidBillPayment
{
    use LocksBills;

    public const string AUDIT = 'payables.bill_payment.voided';

    /** The source event of a void's reversal. */
    public const string EVENT = 'voided';

    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private Periods $periods, private Poster $poster, private AuditWriter $audit) {}

    /**
     * Whether the signed-in user may void $payment now (D20), and it still stands: the payment's page asks this before it
     * offers Void.
     */
    public function allows(BillPayment $payment): bool
    {
        return $payment->voided_at === null && ! self::supplierArchived($payment) && AccessContext::currentCan($this->permissionFor($payment));
    }

    public function handle(BillPayment $payment, ?string $reason): BillPayment
    {
        $this->current->require();
        $userId = AccessContext::require($this->permissionFor($payment))->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'payables.payment.void.reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($payment, $reason, $userId): BillPayment {
            // A payment's supplier and allocations never change, so they are read before the locks.
            $billIds = array_values(BillPaymentAllocation::query()->where('bill_payment_id', $payment->id)->orderBy('bill_id')->get(['bill_id'])
                ->map(fn (BillPaymentAllocation $allocation): string => $allocation->bill_id)->all());
            self::lockSupplierBills($payment->supplier_id, $billIds);
            $locked = BillPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->voided_at !== null) {
                throw new FieldError('payment', 'payables.payment.void.already_voided');
            }
            // An archived supplier is never owed (E2a): the void would leave them owed, out of the pay screen's reach.
            if (self::supplierArchived($locked)) {
                throw new FieldError('payment', 'payables.payment.void.supplier_archived');
            }

            $journal = $this->poster->posted(BillPaymentRecorded::SOURCE_TYPE, $locked->id, BillPaymentRecorded::EVENT)
                ?? throw new LogicException("The journal of payables.bill_payment {$locked->id} recorded is missing.");
            $original = CarbonImmutable::parse($journal->entryDate->toDateString());
            $on = $this->periods->isOpen($original) ? $original : CarbonImmutable::parse($this->clock->today()->toDateString());
            $this->periods->lockOpen($on);
            $this->poster->reverse($journal, $on, $reason, self::EVENT);

            $locked->forceFill(['voided_at' => now(), 'voided_by_user_id' => $userId, 'void_reason' => $reason])->save();
            $this->audit->record(self::AUDIT, $locked, after: [
                'voucher_no' => $locked->voucher_no, 'amount' => $locked->amount->chhetrum, 'withheld_amount' => $locked->withheld_amount->chhetrum, 'reversed_on' => $on->toDateString(),
            ], reason: $reason);
            $payment->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }

    /** Whether $payment's supplier is archived now (read under the supplier's lock inside handle()). */
    private static function supplierArchived(BillPayment $payment): bool
    {
        return Supplier::query()->whereKey($payment->supplier_id)->whereNotNull('archived_at')->exists();
    }

    /** payables.bill.pay on the school day $payment was recorded, for one who has it; payables.bill.approve otherwise. */
    private function permissionFor(BillPayment $payment): string
    {
        $sameDay = $this->clock->local($payment->recorded_at)->toDateString() === $this->clock->today()->toDateString();

        return $sameDay && AccessContext::currentCan(PayablesPermission::BILL_PAY) ? PayablesPermission::BILL_PAY : PayablesPermission::BILL_APPROVE;
    }
}
