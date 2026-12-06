<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Calculation\BillOwed;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\BillPaymentAllocation;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the school owes on its approved bills (design 3.9; plans E2a, E3): each bill's total less what the payments that
 * stand (not voided) have put on it (BillOwed), the tax deducted included (a payment's allocations add up to its amount
 * and the tax deducted). The one place that says what a bill owes: the bill screens, the pay screen, PayBills (under
 * its locks), ArchiveSupplier, the supplier tie (PayablesSubledgerChecks) and the money harness's checker all read it.
 * "Allocations of payments that stand" is the same rule as BillTriggers::withinBill in SQL: the two are changed together.
 * A bill that is not approved (a draft, one waiting, rejected or void) owes nothing and is left out.
 */
final class BillReads
{
    /** The attribute withPaid() loads on a bill: what the payments that stand put on it, in chhetrum. */
    public const string PAID = 'paid_chhetrum';

    /**
     * $bills with what the payments that stand put on each loaded as PAID (one subquery), so owedOn() asks nothing more.
     *
     * @param  Builder<Bill>  $bills
     * @return Builder<Bill>
     */
    public static function withPaid(Builder $bills): Builder
    {
        return $bills->withSum([
            'allocations as '.self::PAID => fn (Builder|HasMany $allocations) => $allocations->whereIn('bill_payment_id', BillPayment::query()->standing()->select('id')),
        ], 'amount');
    }

    /**
     * $bills narrowed, in SQL, to those still owing something: their total above what the payments that stand put on
     * them (the same allocations withPaid() sums, E5 review m5), so a report of what is owed never loads a bill paid in
     * full. Status is the caller's to ask (only an approved bill owes).
     *
     * @param  Builder<Bill>  $bills
     * @return Builder<Bill>
     */
    public static function stillOwing(Builder $bills): Builder
    {
        return $bills->where('bills.total_amount', '>', BillPaymentAllocation::query()->selectRaw('coalesce(sum(amount), 0)')->whereColumn('bill_id', 'bills.id')
            ->whereIn('bill_payment_id', BillPayment::query()->standing()->select('id')));
    }

    /**
     * What the payments that stand put on each of $billIds, by id (none for a bill with nothing on it): one grouped read.
     *
     * @param  list<string>  $billIds
     * @return array<string, Money>
     */
    public static function paidOn(array $billIds): array
    {
        if ($billIds === []) {
            return [];
        }
        $paid = [];
        foreach (BillPaymentAllocation::query()->whereIn('bill_id', $billIds)->whereIn('bill_payment_id', BillPayment::query()->standing()->select('id'))
            ->toBase()->selectRaw('bill_id, sum(amount) as paid')->groupBy('bill_id')->get() as $row) {
            $billId = $row->bill_id ?? null;
            $sum = $row->paid ?? null;
            if (is_string($billId) && is_numeric($sum)) {
                $paid[$billId] = Money::chhetrum((int) $sum);
            }
        }

        return $paid;
    }

    /**
     * What $bill still owes: an approved one its total less what the payments that stand put on it; null when it is not
     * approved or owes nothing. No query when it was read withPaid() (a list reads it per row); otherwise one.
     */
    public static function owedOn(Bill $bill): ?Money
    {
        if ($bill->status !== BillStatus::Approved) {
            return null;
        }
        $attributes = $bill->getAttributes();
        // Loaded withPaid(): null (no allocation) is nothing paid.
        $loaded = $attributes[self::PAID] ?? null;
        $paid = array_key_exists(self::PAID, $attributes)
            ? (is_numeric($loaded) ? Money::chhetrum((int) $loaded) : Money::zero())
            : (self::paidOn([$bill->id])[$bill->id] ?? Money::zero());
        $left = BillOwed::of($bill->total_amount, $paid);

        return $left->isPositive() ? $left : null;
    }

    /**
     * What each of $billIds still owes, by id, for those approved and owing something.
     *
     * @param  list<string>  $billIds
     * @return array<string, Money>
     */
    public static function owed(array $billIds): array
    {
        $owed = [];
        foreach ($billIds === [] ? [] : self::withPaid(Bill::query()->whereKey($billIds)->where('status', BillStatus::Approved))->orderBy('id')->get(['id', 'status', 'total_amount']) as $bill) {
            $left = self::owedOn($bill);
            if ($left !== null) {
                $owed[$bill->id] = $left;
            }
        }

        return $owed;
    }

    /**
     * What the school owes each supplier (or $supplierId alone) on its approved bills, by supplier id, for those owed
     * something: one read of the approved bills.
     *
     * @return array<string, Money>
     */
    public static function owedBySupplier(?string $supplierId = null): array
    {
        $bySupplier = [];
        foreach (self::withPaid(Bill::query()->where('status', BillStatus::Approved)->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId)))
            ->orderBy('id')->get(['id', 'supplier_id', 'status', 'total_amount']) as $bill) {
            $left = self::owedOn($bill);
            if ($left !== null) {
                $bySupplier[$bill->supplier_id] = isset($bySupplier[$bill->supplier_id]) ? $bySupplier[$bill->supplier_id]->plus($left) : $left;
            }
        }

        return $bySupplier;
    }

    /**
     * $supplierId's approved bills that still owe something, with what each owes, oldest due first: what the pay screen
     * offers. One read.
     *
     * @return list<array{bill: Bill, owed: Money}>
     */
    public static function owingOf(string $supplierId): array
    {
        $rows = [];
        foreach (self::withPaid(Bill::query()->where('supplier_id', $supplierId)->where('status', BillStatus::Approved))->orderBy('due_on')->orderBy('bill_date')->orderBy('id')->get() as $bill) {
            $owed = self::owedOn($bill);
            if ($owed !== null) {
                $rows[] = ['bill' => $bill, 'owed' => $owed];
            }
        }

        return $rows;
    }

    /**
     * The standing payments allocated to $billId, oldest first: their id, voucher number and how much of the bill each
     * paid (the bill's page lists them).
     *
     * @return list<array{id: string, voucher_no: string, paid_on: string, amount: Money}>
     */
    public static function paymentsOf(string $billId): array
    {
        return array_values(BillPaymentAllocation::query()->where('bill_id', $billId)->whereIn('bill_payment_id', BillPayment::query()->standing()->select('id'))
            ->with('payment')->get()->sortBy(fn (BillPaymentAllocation $allocation): string => $allocation->payment->paid_on->toDateString().' '.$allocation->payment->voucher_no)
            ->map(fn (BillPaymentAllocation $allocation): array => [
                'id' => $allocation->bill_payment_id,
                'voucher_no' => $allocation->payment->voucher_no,
                'paid_on' => $allocation->payment->paid_on->format('j M Y'),
                'amount' => $allocation->amount,
            ])->all());
    }

    /**
     * Whether a payment that stands is allocated to $bill (VoidBill refuses such a bill; BillTriggers::voidUnpaid): from
     * the PAID it was read withPaid() with (an allocation is always above nothing), else one read.
     */
    public static function isPaid(Bill $bill): bool
    {
        $attributes = $bill->getAttributes();
        if (array_key_exists(self::PAID, $attributes)) {
            $loaded = $attributes[self::PAID];

            return is_numeric($loaded) && (int) $loaded > 0;
        }

        return self::paidOn([$bill->id]) !== [];
    }

    /**
     * The journal $billId's approval posted (P11), as its id and number, or null while it has none. A plain read.
     *
     * @return array{id: string, journal_no: string}|null
     */
    public static function journal(string $billId): ?array
    {
        return self::journalOf(BillApproved::SOURCE_TYPE, $billId, BillApproved::EVENT);
    }

    /**
     * The journal payment $paymentId posted when it was recorded (P13), as its id and number, or null. A plain read.
     *
     * @return array{id: string, journal_no: string}|null
     */
    public static function paymentJournal(string $paymentId): ?array
    {
        return self::journalOf(BillPaymentRecorded::SOURCE_TYPE, $paymentId, BillPaymentRecorded::EVENT);
    }

    /** @return array{id: string, journal_no: string}|null */
    private static function journalOf(string $sourceType, string $sourceId, string $event): ?array
    {
        $ref = app(SourceJournals::class)->journal($sourceType, $sourceId, $event);

        return $ref === null ? null : ['id' => $ref->id, 'journal_no' => $ref->journalNo];
    }

    /**
     * Whether $supplierId has a bill still open (a draft, or one waiting for the principal) or owing something on an
     * approved one (ruling m2: such a supplier is not archived). Read under the supplier's lock, which every bill of
     * theirs is written under.
     */
    public static function holdsSupplier(string $supplierId): bool
    {
        if (Bill::query()->where('supplier_id', $supplierId)->whereIn('status', [BillStatus::Draft, BillStatus::Submitted])->exists()) {
            return true;
        }

        return self::owedBySupplier($supplierId) !== [];
    }
}
