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
 * How the bill Actions lock and write a bill (plan E2a lock order, M8): the suppliers and the bill locked in order, the
 * caller's bill brought up to date, a draft's lines rewritten, and a supplier's bill number kept to one standing bill.
 */
trait LocksBills
{
    /**
     * The suppliers $supplierIds FOR UPDATE in id order (lock order step 2: all payables work for one supplier is
     * serialised), then $bill FOR UPDATE with its lines and supplier (step 4). Its supplier is among those locked, or
     * locked after when a draft was moved to another supplier meanwhile (a draft's work only).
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
