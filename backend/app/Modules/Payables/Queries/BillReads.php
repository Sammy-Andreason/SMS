<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Calculation\BillOwed;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Posting\BillApproved;
use App\Platform\Money\Money;

/**
 * What the school owes on its approved bills (design 3.9; plan E2a): each bill's total less what the payments that
 * stand have put on it (BillOwed). Nothing is put on a bill until E3 adds payments, so for now an approved bill owes
 * its whole total. A bill that is not approved (a draft, one waiting, rejected or void) owes nothing and is left out.
 */
final class BillReads
{
    /**
     * What $bill, as loaded, still owes: an approved one its total less what is put on it; null when it is not approved
     * or owes nothing. No query of its own (a list reads it per row).
     */
    public static function owedOn(Bill $bill): ?Money
    {
        if ($bill->status !== BillStatus::Approved) {
            return null;
        }
        $left = BillOwed::of($bill->total_amount, Money::zero());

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
        foreach ($billIds === [] ? [] : Bill::query()->whereKey($billIds)->where('status', BillStatus::Approved)->orderBy('id')->get(['id', 'status', 'total_amount']) as $bill) {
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
        foreach (Bill::query()->where('status', BillStatus::Approved)->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId))
            ->orderBy('id')->get(['id', 'supplier_id', 'status', 'total_amount']) as $bill) {
            $left = self::owedOn($bill);
            if ($left !== null) {
                $bySupplier[$bill->supplier_id] = isset($bySupplier[$bill->supplier_id]) ? $bySupplier[$bill->supplier_id]->plus($left) : $left;
            }
        }

        return $bySupplier;
    }

    /**
     * The journal $billId's approval posted (P11), as its id and number, or null while it has none. A plain read.
     *
     * @return array{id: string, journal_no: string}|null
     */
    public static function journal(string $billId): ?array
    {
        $ref = app(SourceJournals::class)->journal(BillApproved::SOURCE_TYPE, $billId, BillApproved::EVENT);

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
