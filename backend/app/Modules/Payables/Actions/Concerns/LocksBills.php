<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions\Concerns;

use App\Modules\Payables\BillStatus;
use App\Modules\Payables\DuplicateBillNumber;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Models\Supplier;
use App\Platform\Database\ConstraintMode;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * How the bill and payment Actions lock (plan E2a lock order, M8; E3) and write a bill: the suppliers and the bills
 * locked in order, the caller's bill brought up to date, a draft's lines rewritten, and a supplier's bill number kept to
 * one standing bill.
 *
 * The payables lock order, the one place it is written down (the plan's Global Constraints, steps 1 to 8); an Action
 * takes only the steps it needs, always in this order:
 * 1. the school's settings lock, when it reads the approval limit (SubmitBill);
 * 2. the supplier row(s) FOR UPDATE, in id order (lockSuppliers): all payables work for one supplier is serialised
 *    here, so a payment re-reads what a bill owes after any other payment, void or bill void of theirs committed;
 * 3. the supplier's bills FOR UPDATE, in id order (lockBill for one; lockSupplierBills for the bills a payment pays,
 *    and for those a voided payment paid);
 * 4. the document's own row FOR UPDATE (a payment being voided; a new payment is its own);
 * 5. the money account's balance lock (Ledger MoneyAccounts::lockBalance(), a transaction advisory lock keyed by the
 *    Ledger, E4; phase E review I2): every voucher of a float and every cash count of the account takes it before it
 *    reads the balance, so two vouchers never overdraw the float between them (Banking's transfer out of a float takes
 *    the same lock, and so does anything that takes money out of cash on hand: a bill paid in cash, PayBills, after
 *    its bills; MoneyAccounts::lockCash()); no supplier or bill is locked with it (a voucher has neither), and a voucher's void takes only
 *    step 4 (its own row) and 6, since it puts money back (the bank account rows are F3a's, here too);
 * 5a. an account the user chose, FOR SHARE (ChartAccounts::lockPostable()): a bill line's or a
 *    voucher's expense account, at submit, approval and record, before the month (review m7); the Poster takes each
 *    line's account FOR SHARE again in step 8, which it already holds;
 * 6. the entry month (Periods::lockOpen), months in date order;
 * 7. the document's own counter (Numbering: the voucher number);
 * 8. Poster::post or reverse (the journal counter, then each line's account FOR SHARE).
 * The database's own checks take the bill again under the writer's lock (BillTriggers::withinBill: FOR UPDATE, step 3,
 * already held), and never lock an insert-only allocation.
 */
trait LocksBills
{
    /**
     * The suppliers $supplierIds FOR UPDATE in id order (lock order step 2: all payables work for one supplier is
     * serialised), then $bill FOR UPDATE with its lines and supplier (step 3). Its supplier is among those locked, or
     * locked after when a draft was moved to another supplier meanwhile (a draft's work only). That one lock out of
     * order is accepted (Phase E review m8): it is a draft's, and Postgres breaks a deadlock with an error, never a hang.
     *
     * @param  list<string>  $supplierIds  others to lock with the bill's own (a draft moved to another supplier)
     */
    private static function lockBill(Bill $bill, array $supplierIds = []): Bill
    {
        $own = Bill::query()->whereKey($bill->id)->value('supplier_id');
        $locked = self::lockSuppliers([...$supplierIds, ...(is_string($own) ? [$own] : [])]);
        $row = Bill::query()->with(['lines', 'supplier'])->lockForUpdate()->findOrFail($bill->id);
        if (! in_array($row->supplier_id, $locked, true)) {
            self::lockSuppliers([$row->supplier_id]);
        }

        return $row;
    }

    /**
     * The suppliers $ids FOR UPDATE, in id order; the ids of those found.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function lockSuppliers(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return array_values(Supplier::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id'])->map(fn (Supplier $supplier): string => $supplier->id)->all());
    }

    /**
     * Step 2 then 3 for a payment: $supplierId FOR UPDATE (null when the school has no such supplier), then its bills
     * $billIds FOR UPDATE in id order; those found, in id order (another supplier's are among them, for the caller to
     * refuse).
     *
     * @param  list<string>  $billIds
     * @return Collection<int, Bill>|null
     */
    private static function lockSupplierBills(string $supplierId, array $billIds): ?Collection
    {
        if (self::lockSuppliers([$supplierId]) === []) {
            return null;
        }
        $ids = array_values(array_unique($billIds));
        sort($ids);

        return $ids === [] ? new Collection : Bill::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
    }

    /** The caller's $bill as the Action left its locked copy. */
    private static function sync(Bill $bill, Bill $locked): void
    {
        $bill->setRawAttributes($locked->getAttributes(), true);
        $bill->setRelation('lines', $locked->lines);
    }

    /**
     * $bill's lines replaced by $rows (plan M8: the lines are its work in progress; the bill itself is never deleted),
     * set as its loaded lines, and checked against its total at once (`bill_lines_sum`, design 3.9).
     *
     * @param  list<array{expense_account_id: string, description: string, amount: Money}>  $rows
     */
    private static function writeLines(Bill $bill, array $rows): Bill
    {
        foreach ($bill->lines()->get() as $old) {
            $old->delete();
        }
        $written = [];
        foreach ($rows as $index => $row) {
            $written[] = BillLine::query()->create([...$row, 'bill_id' => $bill->id, 'line_no' => $index + 1]);
        }
        ConstraintMode::check('bill_lines_sum');

        return $bill->setRelation('lines', new Collection($written));
    }

    /**
     * Refuses $number on another bill of $supplierId that stands (not rejected or void; DuplicateBillNumber, with the
     * first of them), read under the supplier's lock, which every bill of theirs is written under.
     */
    private static function assertNumberFree(string $supplierId, ?string $number, ?string $exceptId): void
    {
        if ($number === null) {
            return;
        }
        $first = Bill::query()->where('supplier_id', $supplierId)->where('supplier_bill_no', $number)
            ->whereNotIn('status', [BillStatus::Rejected, BillStatus::Void])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->orderBy('bill_date')->orderBy('id')->first();
        if ($first !== null) {
            throw new DuplicateBillNumber($first->id, $first->bill_date->format('j M Y'), $first->description);
        }
    }
}
