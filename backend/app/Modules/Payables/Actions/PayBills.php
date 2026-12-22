<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Payables\Actions\Concerns\LocksBills;
use App\Modules\Payables\Actions\Input\CheckedBillPayment;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\BillPaymentAllocation;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\PayMethod;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\ConstraintMode;
use App\Platform\Database\FormId;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\BankLines;
use App\Platform\Ui\BankLineSave;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pays a supplier's bills (design 3.9, 4.4 P13, 5.2 to 5.5; D39, D28; plan E3; Review Focus 1): one payment of one
 * supplier, by bank transfer or cheque from a bank account (with its transfer or cheque number) or in cash from cash on
 * hand (with none), settling each of its approved bills given by at most what it still owes, with what was deducted at
 * source (D39: typed, no rate held), in one transaction: the payment, its allocations (adding up to its amount and the
 * tax deducted), its voucher number (PV-, gapless per financial year) and its journal (P13). Needs payables.bill.pay
 * (the accountant's). No approval step: neither the design nor the plan has one for a payment, and every bill it pays
 * was approved already (a bill not approved is refused here and by the database), and an opening bill that needs
 * confirming is paid only once confirmed (`bills|payables.payment.opening_unconfirmed`, ConfirmOpeningBill, review I1). Audited
 * `payables.bill_payment.recorded`. After the commit its voucher is rendered and stored (StoreVoucher; on failure
 * RenderVoucherJob).
 *
 * The form's id first (design 5.3, FormId): a double submit returns the payment it recorded, read before any lock and
 * again under the supplier's lock (the first submit may have committed while this one waited), so a payment of a
 * whole bill sent twice is the one payment, not refused as paid already; the same id with other details is refused
 * (`form|payables.payment.changed`), and so is the id of a payment voided since (`form|payables.payment.id_voided`).
 * Tax deducted below nothing (`withheld|payables.payment.withheld_negative`) and a reference over CheckedBillPayment::REFERENCE_MAX
 * characters (`reference|payables.payment.reference_too_long`) are refused as given (Input\CheckedBillPayment, before
 * any lock). Then the locks (Concerns\LocksBills: the supplier, its bills in id order, the entry month, the voucher
 * counter, the Poster's; opened from a bank statement line, that line's bank row after the bills, as Banking's step 5,
 * a line matched or set aside already refused (`form|ui.bank_line.done`), another account than its bank too
 * (`paid_from_account_id|payables.payment.line_bank_fixed`), and the payment matched to the line before the
 * transaction ends: live re-test N9), and what each bill owes read again under them (BillReads, the one rule of
 * what is owed), so two payments of a bill at once never pay it twice (the second reads what the first committed). A
 * fact date after today, before the switch-over date or before the latest day any of its bills was entered in the books
 * is refused; so is a transfer or cheque number already on a standing payment from the same money account
 * (`reference|payables.payment.reference_taken`, naming its voucher; live test M5); a closed month is refused (`paid_on|payables.payment.period_closed`) unless the accountant asks to post on
 * today's date instead (`$postToday`, design 5.4: the paid date is kept).
 */
final readonly class PayBills
{
    use LocksBills;

    public const string AUDIT = 'payables.bill_payment.recorded';

    /** The payment vouchers' counter, per financial year (D28). */
    public const string COUNTER = 'payables.voucher';

    /** The voucher number format setting (D28: PV-{FY}-{000000}). */
    public const string FORMAT = 'payables.voucher.format';

    /** A paid date in a closed month, without "post on today's date instead" (design 5.4). */
    public const string PERIOD_CLOSED = 'payables.payment.period_closed';

    /** A date in no month of the books yet: its financial year is not made. */
    public const string PERIOD_MISSING = 'payables.payment.period_missing';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private BooksSetup $books,
        private MoneyAccounts $accounts,
        private Periods $periods,
        private Numbering $numbering,
        private Poster $poster,
        private AuditWriter $audit,
        private StoreVoucher $voucher,
        private BankLines $bankLines,
    ) {}

    /**
     * @param  array<string, Money>  $billAmounts  bill id => what this payment settles of it
     * @param  BankLineSave|null  $fromLine  the bank statement line the form was opened from, held and matched here (live re-test N9)
     */
    public function handle(string $id, string $supplierId, array $billAmounts, PayMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn, Money $withheld, bool $postToday = false, ?BankLineSave $fromLine = null): BillPayment
    {
        $this->current->require();
        $userId = AccessContext::require(PayablesPermission::BILL_PAY)->userId;
        $in = CheckedBillPayment::of($id, $supplierId, $billAmounts, $method, $paidFromAccountId, $reference, $paidOn, $withheld, $postToday);

        $payment = FormId::replayOrRun(BillPayment::query(), $in->id, $in->hash(), fn (): BillPayment => $this->record($in, $userId, $fromLine),
            new FieldError('form', 'payables.payment.changed'), new FieldError('form', 'payables.payment.id_invalid'), new FieldError('form', 'payables.payment.id_voided'));

        // Rendered and stored once the payment has committed (at once when the caller holds no transaction); a failure
        // leaves the payment and queues a retry. Asked on a replay too: it renders nothing once stored.
        DB::afterCommit(fn () => $this->voucher->handle($payment));

        return $payment;
    }

    private function record(CheckedBillPayment $in, string $userId, ?BankLineSave $fromLine): BillPayment
    {
        $bills = self::lockSupplierBills($in->supplierId, $in->billIds()) ?? throw new FieldError('supplier', 'payables.payment.supplier_unknown');
        $existing = self::same($in);
        if ($existing !== null) {
            return $existing;
        }
        // Lock order step 5 (Banking's): the statement line it was opened from, its bank locked until it is matched
        // below; a line matched or set aside already is refused, and so is another account than the line's bank (live
        // re-test N6, N9).
        $lineBank = $this->bankLines->hold($fromLine);
        if ($lineBank !== null && $in->paidFromAccountId !== $lineBank) {
            throw new FieldError('paid_from_account_id', 'payables.payment.line_bank_fixed');
        }

        // Step 5: cash on hand (or a float) the payment leaves waits on its balance lock; a bank takes none.
        $fromCash = $this->accounts->lockCash($in->paidFromAccountId);

        $this->checkBills($bills, $in);
        $this->checkFacts($bills, $in);
        // The paid date, or today's when its month is closed and the accountant asked (design 5.4), its month locked
        // open (step 6) before the voucher number (step 7).
        [$entryDate, $year] = $this->periods->lockOpenOrToday($in->paidOn, $in->postToday, 'paid_on', self::PERIOD_CLOSED, self::PERIOD_MISSING);
        // The cash guard (full test walk 2, Major 1): what leaves the cash box, the amount less the tax deducted, may
        // not take any day from the entry date on below nothing.
        if ($fromCash) {
            $available = $this->accounts->canLeave($in->paidFromAccountId, $entryDate);
            if ($in->amount()->compare($available) > 0) {
                throw new FieldError('paid_from_account_id', 'payables.payment.cash_overdrawn', ['available' => $available->format()]);
            }
        }
        $voucherNo = $this->numbering->formatted(self::COUNTER, self::FORMAT, $year)->number;
        // Asked under the voucher counter's lock, so payments of the same financial year wait for each other (review minor 1).
        self::checkReferenceFree($in);

        $amount = $in->amount();
        $payment = new BillPayment([
            'supplier_id' => $in->supplierId,
            'voucher_no' => $voucherNo,
            'paid_on' => $in->paidOn->toDateString(),
            'entry_date' => $entryDate->toDateString(),
            'method' => $in->method,
            'paid_from_account_id' => $in->paidFromAccountId,
            'reference' => $in->reference,
            'reference_key' => $in->referenceKey(),
            'amount' => $amount,
            'withheld_amount' => $in->withheld,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            'payload_hash' => $in->hash(),
        ]);
        $payment->id = $in->id;
        $payment->save();
        foreach ($in->billAmounts as $billId => $part) {
            BillPaymentAllocation::query()->create(['bill_payment_id' => $payment->id, 'bill_id' => $billId, 'amount' => $part]);
        }
        ConstraintMode::check('bill_payment_allocations_sum');

        $supplier = Supplier::query()->findOrFail($in->supplierId);
        $this->poster->post(BillPaymentRecorded::request($payment->id, $in->supplierId, $amount, $in->withheld, $in->paidFromAccountId, $entryDate,
            (string) __('payables.payment.journal', ['voucher' => $voucherNo, 'supplier' => $supplier->name])));
        $this->audit->record(self::AUDIT, $payment, after: [
            'voucher_no' => $voucherNo, 'supplier_id' => $in->supplierId, 'amount' => $amount->chhetrum, 'withheld_amount' => $in->withheld->chhetrum,
            'method' => $in->method->value, 'paid_on' => $in->paidOn->toDateString(), 'entry_date' => $entryDate->toDateString(), 'bills' => count($in->billAmounts),
        ]);
        $this->bankLines->match($fromLine, BillPaymentRecorded::SOURCE_TYPE, $payment->id, $entryDate, $amount);

        return $payment;
    }

    /**
     * Each bill, as locked: the supplier's, approved (an opening bill is one), and paid by at most what it owes now
     * (BillReads, read under the locks; Review Focus 1).
     *
     * @param  Collection<int, Bill>  $bills
     */
    private function checkBills(Collection $bills, CheckedBillPayment $in): void
    {
        $found = $bills->keyBy('id');
        foreach ($in->billIds() as $billId) {
            $bill = $found->get($billId);
            if (! $bill instanceof Bill || $bill->supplier_id !== $in->supplierId || $bill->status !== BillStatus::Approved) {
                throw new FieldError('bills', 'payables.payment.bill_not_payable');
            }
            // An opening bill above the limit is paid once someone other than its recorder has confirmed it (review I1).
            if ($bill->awaitsConfirmation()) {
                throw new FieldError('bills', 'payables.payment.opening_unconfirmed');
            }
        }

        $owed = BillReads::owed($in->billIds());
        foreach ($in->billAmounts as $billId => $part) {
            if ($part->compare($owed[$billId] ?? Money::zero()) > 0) {
                throw new FieldError('bills', 'payables.payment.over_owed');
            }
        }
    }

    /**
     * The money account a live one of the method's kind (MoneyAccounts::assertTakes(), the one rule: asked first, so an
     * archived or non-postable one never reaches the lines trigger); the reference as the method needs; the paid date not
     * after the school's today, nor before the switch-over date, nor before the latest day any of the bills was entered
     * in the books (a supplier is not paid for a bill the books do not hold yet).
     *
     * @param  Collection<int, Bill>  $bills
     */
    private function checkFacts(Collection $bills, CheckedBillPayment $in): void
    {
        $this->accounts->assertTakes($in->paidFromAccountId, $in->method->accountKind(),
            new FieldError('paid_from_account_id', 'payables.payment.account_invalid'), new FieldError('paid_from_account_id', 'payables.payment.account_kind'));
        if ($in->method->needsReference() && $in->reference === null) {
            throw new FieldError('reference', 'payables.payment.reference_required');
        }
        if (! $in->method->needsReference() && $in->reference !== null) {
            throw new FieldError('reference', 'payables.payment.reference_for_cash');
        }

        $day = $in->paidOn->toDateString();
        if ($day > $this->clock->today()->toDateString()) {
            throw new FieldError('paid_on', 'payables.payment.date_future');
        }
        $switchOver = $this->books->switchOverDate() ?? throw new FieldError('form', 'ledger.books.not_set_up');
        if ($day < $switchOver->toDateString()) {
            throw new FieldError('paid_on', 'payables.payment.before_switch_over');
        }
        foreach ($bills as $bill) {
            if ($bill->entry_date !== null && $day < $bill->entry_date->toDateString()) {
                throw new FieldError('paid_on', 'payables.payment.before_bill');
            }
        }
    }

    /**
     * A transfer or cheque number already on a standing (not voided) payment from the same money account, compared by
     * its key (ReferenceKey: case, spaces and dashes ignored), is refused naming that payment's voucher, as Fees refuses
     * a repeated journal number (live test M5, controller's ruling). Asked after the replay check, so a double submit
     * is still the one payment. Read under the voucher counter's row lock, taken per financial year, so a second payment
     * in the same year reads after the first has committed (READ COMMITTED). Two payments in different financial years
     * could still both pass: nothing stores the rule as a unique index. A refusal rolls back the counter.
     */
    private static function checkReferenceFree(CheckedBillPayment $in): void
    {
        $key = $in->referenceKey();
        if ($key === null) {
            return;
        }
        $earlier = BillPayment::query()->standing()->where('paid_from_account_id', $in->paidFromAccountId)->where('reference_key', $key)
            ->with('supplier')->orderBy('recorded_at')->first();
        if ($earlier !== null) {
            throw new FieldError('reference', 'payables.payment.reference_taken', [
                'voucher' => $earlier->voucher_no, 'date' => $earlier->paid_on->format('j M Y'), 'supplier' => $earlier->supplier->name ?? '',
            ]);
        }
    }

    /**
     * The payment already recorded under the form's id when its payload hash matches (a double submit); one under the id
     * with another payload is refused (`form|payables.payment.changed`), one voided since too
     * (`form|payables.payment.id_voided`, never "recorded" again, as E2b rules for an opening bill, review m7); null
     * when there is none (FormId::replayed).
     */
    private static function same(CheckedBillPayment $in): ?BillPayment
    {
        return FormId::replayed(BillPayment::query(), $in->id, $in->hash(), new FieldError('form', 'payables.payment.changed'), new FieldError('form', 'payables.payment.id_voided'));
    }
}
