<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Payables\Actions\Concerns\LocksBills;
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
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Support\ReferenceKey;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays a supplier's bills (design 3.9, 4.4 P13, 5.2 to 5.5; D39, D28; plan E3; Review Focus 1): one payment of one
 * supplier, by bank transfer or cheque from a bank account (with its transfer or cheque number) or in cash from cash on
 * hand (with none), settling each of its approved bills given by at most what it still owes, with what was deducted at
 * source (D39: typed, no rate held), in one transaction: the payment, its allocations (adding up to its amount and the
 * tax deducted), its voucher number (PV-, gapless per financial year) and its journal (P13). Needs payables.bill.pay
 * (the accountant's). No approval step: neither the design nor the plan has one for a payment, and every bill it pays
 * was approved already (a bill not approved is refused here and by the database). Audited
 * `payables.bill_payment.recorded`. After the commit its voucher is rendered and stored (StoreVoucher; on failure
 * RenderVoucherJob).
 *
 * The form's id first (design 5.3, FormId): a double submit returns the payment it recorded, read before any lock and
 * again under the supplier's lock (the first submit may have committed while this one waited), so a payment of a
 * whole bill sent twice is the one payment, not refused as paid already; the same id with other details is refused
 * (`form|payables.payment.changed`), and so is the id of a payment voided since (`form|payables.payment.id_voided`).
 * Tax deducted below nothing (`withheld|payables.payment.withheld_negative`) and a reference over REFERENCE_MAX
 * characters (`reference|payables.payment.reference_too_long`) are refused as given. Then the locks (Concerns\LocksBills: the supplier, its bills in id order, the entry
 * month, the voucher counter, the Poster's), and what each bill owes read again under them (BillReads, the one rule of
 * what is owed), so two payments of a bill at once never pay it twice (the second reads what the first committed). A
 * fact date after today, before the switch-over date or before the latest day any of its bills was entered in the books
 * is refused; a closed month is refused (`paid_on|payables.payment.period_closed`) unless the accountant asks to post on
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

    /** The longest transfer or cheque number taken, as the pay screen limits it. */
    public const int REFERENCE_MAX = 50;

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
    ) {}

    /**
     * @param  array<string, Money>  $billAmounts  bill id => what this payment settles of it
     */
    public function handle(string $id, string $supplierId, array $billAmounts, PayMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn, Money $withheld, bool $postToday = false): BillPayment
    {
        $this->current->require();
        $userId = AccessContext::require(PayablesPermission::BILL_PAY)->userId;
        $id = FormId::newOrValid($id, new FieldError('form', 'payables.payment.id_invalid'));
        ksort($billAmounts);
        $reference = FieldInput::text($reference, new FieldError('reference', 'payables.payment.reference_too_long'), self::REFERENCE_MAX);
        $referenceKey = ReferenceKey::of($reference);
        // Only spaces and dashes typed is no reference.
        $reference = $referenceKey === null ? null : $reference;
        $paidOn = CarbonImmutable::parse($paidOn->toDateString());
        $hash = self::hash($supplierId, $billAmounts, $method, $paidFromAccountId, $reference, $paidOn, $withheld, $postToday);

        $payment = self::same($id, $hash) ?? $this->checkedAndRecorded($id, $hash, $userId, $supplierId, $billAmounts, $method, $paidFromAccountId, $reference, $referenceKey, $paidOn, $withheld, $postToday);

        // Rendered and stored once the payment has committed (at once when the caller holds no transaction); a failure
        // leaves the payment and queues a retry. Asked on a replay too: it renders nothing once stored.
        DB::afterCommit(fn () => $this->voucher->handle($payment));

        return $payment;
    }

    /**
     * @param  array<string, Money>  $billAmounts
     */
    private function checkedAndRecorded(string $id, string $hash, string $userId, string $supplierId, array $billAmounts, PayMethod $method, string $paidFromAccountId, ?string $reference, ?string $referenceKey, CarbonImmutable $paidOn, Money $withheld, bool $postToday): BillPayment
    {
        if ($billAmounts === []) {
            throw new FieldError('bills', 'payables.payment.no_bills');
        }
        foreach ($billAmounts as $billId => $amount) {
            // A bill the form cannot have offered (no id at all) is no bill of the supplier's.
            if (! Str::isUuid((string) $billId)) {
                throw new FieldError('bills', 'payables.payment.bill_not_payable');
            }
            if (! $amount->isPositive()) {
                throw new FieldError('bills', 'payables.payment.amount_required');
            }
        }
        if ($withheld->compare(Money::zero()) < 0) {
            throw new FieldError('withheld', 'payables.payment.withheld_negative');
        }
        $settled = Money::sum($billAmounts);
        if ($withheld->compare($settled) >= 0) {
            throw new FieldError('withheld', 'payables.payment.withheld_too_much');
        }

        try {
            return Transactions::run(fn (): BillPayment => $this->record($id, $hash, $userId, $supplierId, $billAmounts, $method, $paidFromAccountId, $reference, $referenceKey, $paidOn, $withheld, $postToday));
        } catch (QueryException $e) {
            // The id taken meanwhile: the same payload is that payment; another, or another school's id, is refused.
            return FormId::answer($e, BillPayment::query(), $id, self::sameAs($hash), new FieldError('form', 'payables.payment.changed'), new FieldError('form', 'payables.payment.id_invalid')) ?? throw $e;
        }
    }

    /**
     * @param  array<string, Money>  $billAmounts
     */
    private function record(string $id, string $hash, string $userId, string $supplierId, array $billAmounts, PayMethod $method, string $paidFromAccountId, ?string $reference, ?string $referenceKey, CarbonImmutable $paidOn, Money $withheld, bool $postToday): BillPayment
    {
        $bills = self::lockSupplierBills($supplierId, array_map(strval(...), array_keys($billAmounts))) ?? throw new FieldError('supplier', 'payables.payment.supplier_unknown');
        $existing = self::same($id, $hash);
        if ($existing !== null) {
            return $existing;
        }

        $this->checkBills($bills, $supplierId, $billAmounts);
        $this->checkFacts($bills, $method, $paidFromAccountId, $reference, $paidOn);
        [$entryDate, $year] = $this->lockEntryMonth($paidOn, $postToday);
        $voucherNo = $this->numbering->formatted(self::COUNTER, self::FORMAT, $year)->number;

        $settled = Money::sum($billAmounts);
        $amount = $settled->minus($withheld);
        $payment = new BillPayment([
            'supplier_id' => $supplierId,
            'voucher_no' => $voucherNo,
            'paid_on' => $paidOn->toDateString(),
            'entry_date' => $entryDate->toDateString(),
            'method' => $method,
            'paid_from_account_id' => $paidFromAccountId,
            'reference' => $reference,
            'reference_key' => $referenceKey,
            'amount' => $amount,
            'withheld_amount' => $withheld,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            'payload_hash' => $hash,
        ]);
        $payment->id = $id;
        $payment->save();
        foreach ($billAmounts as $billId => $part) {
            BillPaymentAllocation::query()->create(['bill_payment_id' => $payment->id, 'bill_id' => (string) $billId, 'amount' => $part]);
        }
        ConstraintMode::check('bill_payment_allocations_sum');

        $supplier = Supplier::query()->findOrFail($supplierId);
        $this->poster->post(BillPaymentRecorded::request($payment->id, $supplierId, $amount, $withheld, $paidFromAccountId, $entryDate,
            (string) __('payables.payment.journal', ['voucher' => $voucherNo, 'supplier' => $supplier->name])));
        $this->audit->record(self::AUDIT, $payment, after: [
            'voucher_no' => $voucherNo, 'supplier_id' => $supplierId, 'amount' => $amount->chhetrum, 'withheld_amount' => $withheld->chhetrum,
            'method' => $method->value, 'paid_on' => $paidOn->toDateString(), 'entry_date' => $entryDate->toDateString(), 'bills' => count($billAmounts),
        ]);

        return $payment;
    }

    /**
     * Each bill, as locked: the supplier's, approved (an opening bill is one), and paid by at most what it owes now
     * (BillReads, read under the locks; Review Focus 1).
     *
     * @param  Collection<int, Bill>  $bills
     * @param  array<string, Money>  $billAmounts
     */
    private function checkBills(Collection $bills, string $supplierId, array $billAmounts): void
    {
        $found = $bills->keyBy('id');
        foreach (array_keys($billAmounts) as $billId) {
            $bill = $found->get($billId);
            if (! $bill instanceof Bill || $bill->supplier_id !== $supplierId || $bill->status !== BillStatus::Approved) {
                throw new FieldError('bills', 'payables.payment.bill_not_payable');
            }
        }

        $owed = BillReads::owed(array_map(strval(...), array_keys($billAmounts)));
        foreach ($billAmounts as $billId => $part) {
            if ($part->compare($owed[$billId] ?? Money::zero()) > 0) {
                throw new FieldError('bills', 'payables.payment.over_owed');
            }
        }
    }

    /**
     * The money account a live one of the method's kind (asked first, so an archived or non-postable one never reaches
     * the lines trigger); the reference as the method needs; the paid date not after the school's today, nor before the
     * switch-over date, nor before the latest day any of the bills was entered in the books (a supplier is not paid for
     * a bill the books do not hold yet).
     *
     * @param  Collection<int, Bill>  $bills
     */
    private function checkFacts(Collection $bills, PayMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn): void
    {
        if (! $this->accounts->isMoneyAccount($paidFromAccountId)) {
            throw new FieldError('paid_from_account_id', 'payables.payment.account_invalid');
        }
        if (! $this->accounts->isMoneyAccount($paidFromAccountId, $method->accountKind())) {
            throw new FieldError('paid_from_account_id', 'payables.payment.account_kind');
        }
        if ($method->needsReference() && $reference === null) {
            throw new FieldError('reference', 'payables.payment.reference_required');
        }
        if (! $method->needsReference() && $reference !== null) {
            throw new FieldError('reference', 'payables.payment.reference_for_cash');
        }

        $day = $paidOn->toDateString();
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
     * The day the books see the payment (design 5.4) with its month locked open, and that month's financial year: the
     * paid date when its month is open; when it is not, today's, if the accountant asked to post on today's date instead
     * (the paid date kept on the voucher and for matching), else refused on the paid date. With today's month closed
     * too, the ledger's own refusal stands (`entry_date|ledger.period_closed`). A date in no month of the books is
     * `payables.payment.period_missing`, on the paid date or on today's.
     *
     * @return array{CarbonImmutable, string}
     */
    private function lockEntryMonth(CarbonImmutable $paidOn, bool $postToday): array
    {
        try {
            return [$paidOn, $this->periods->lockOpen($paidOn)];
        } catch (PostingRefused $refused) {
            if ($refused->noMonth) {
                throw new PostingRefused(self::PERIOD_MISSING, 'paid_on');
            }
            if (! $postToday) {
                throw new PostingRefused(self::PERIOD_CLOSED, 'paid_on');
            }
            $today = CarbonImmutable::parse($this->clock->today()->toDateString());

            try {
                return [$today, $this->periods->lockOpen($today)];
            } catch (PostingRefused $closed) {
                throw $closed->noMonth ? new PostingRefused(self::PERIOD_MISSING, 'entry_date') : $closed;
            }
        }
    }

    /**
     * What was submitted under the form's id: every input, the bill amounts in bill id order.
     *
     * @param  array<string, Money>  $billAmounts  in bill id order
     */
    private static function hash(string $supplierId, array $billAmounts, PayMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn, Money $withheld, bool $postToday): string
    {
        return hash('sha256', (string) json_encode([
            'supplier_id' => $supplierId,
            'bills' => array_map(fn (Money $amount): int => $amount->chhetrum, $billAmounts),
            'method' => $method->value,
            'paid_from_account_id' => $paidFromAccountId,
            'reference' => $reference,
            'paid_on' => $paidOn->toDateString(),
            'withheld' => $withheld->chhetrum,
            'post_today' => $postToday,
        ]));
    }

    /**
     * The payment already recorded under the id when its payload hash matches (a double submit); one under the id with
     * another payload is refused (`form|payables.payment.changed`); null when there is none (FormId).
     */
    private static function same(string $id, string $hash): ?BillPayment
    {
        return FormId::find(BillPayment::query(), $id, self::sameAs($hash), new FieldError('form', 'payables.payment.changed'));
    }

    /**
     * @return Closure(BillPayment): bool whether a payment saved under the id is this submission; one voided since is
     *                                    refused (`form|payables.payment.id_voided`), never "recorded" again (as E2b rules
     *                                    for an opening bill, review m7)
     */
    private static function sameAs(string $hash): Closure
    {
        return fn (BillPayment $existing): bool => $existing->voided_at !== null
            ? throw new FieldError('form', 'payables.payment.id_voided')
            : $existing->payload_hash === $hash;
    }
}
