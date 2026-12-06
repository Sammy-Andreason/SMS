<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Posting\BillApproved;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the payables reports read (design 8.1; plan E5). Plain reads: no writes, no locks (ReportOutput reads a report's
 * rows in a read-only snapshot).
 *
 * What a bill owes is BillReads' (BillOwed), never worked out here. What a bill charged is its lines: an approved bill's
 * by its entry date (the day its journal posted), a voided one's too, since its journal stands in the books on that day;
 * its void gives the same lines back on its reversal's day (SourceJournals). An opening bill is no expense of these books
 * (it debits opening balance equity, P12), so it is left out of what was charged.
 */
final readonly class PayablesReportReads
{
    public function __construct(private SourceJournals $journals) {}

    /**
     * Every approved bill that still owes something, with what it owes and its supplier loaded, oldest due first; with
     * $dueBy, only those due on or before it. One read, of the bills still owing only (BillReads::stillOwing).
     *
     * @return list<array{bill: Bill, owed: Money}>
     */
    public function owing(?CarbonImmutable $dueBy = null): array
    {
        $bills = Bill::query()->where('status', BillStatus::Approved)->with('supplier')
            ->when($dueBy !== null, fn (Builder $query) => $query->where('due_on', '<=', $dueBy?->toDateString()));
        $rows = [];
        foreach (BillReads::withPaid(BillReads::stillOwing($bills))->orderBy('due_on')->orderBy('bill_date')->orderBy('id')->get() as $bill) {
            $owed = BillReads::owedOn($bill);
            if ($owed !== null) {
                $rows[] = ['bill' => $bill, 'owed' => $owed];
            }
        }

        return $rows;
    }

    /**
     * What the bills charged from $from to $to, both included (by entry date; opening bills left out; voided ones in),
     * and what voids gave back in the range (by the reversal's day), grouped by `account` (a line's account id) or by
     * `supplier` (the bill's supplier id), with how many bills charged each group.
     *
     * @param  'account'|'supplier'  $by
     * @return array<string, array{charged: Money, voided: Money, bills: int}> group id => figures
     */
    public function expenses(CarbonImmutable $from, CarbonImmutable $to, string $by): array
    {
        /** @var array<string, array{charged: Money, voided: Money}> $groups */
        $groups = [];
        /** @var array<string, array<string, true>> $bills */
        $bills = [];
        $add = function (string $group, string $field, Money $amount) use (&$groups): void {
            $groups[$group] ??= ['charged' => Money::zero(), 'voided' => Money::zero()];
            $groups[$group][$field] = $groups[$group][$field]->plus($amount);
        };

        $charged = Bill::query()->where('is_opening', false)->whereIn('status', [BillStatus::Approved, BillStatus::Void])
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])->select('id');
        foreach ($this->lineSums($charged, $by) as $row) {
            $add($row['group'], 'charged', $row['amount']);
            $bills[$row['group']][$row['bill_id']] = true;
        }

        // A void lands on its reversal's day, never after the day it was voided: a void whose reversal falls in the range
        // was voided on or after $from (in the school's time zone, so a day earlier in UTC is read too).
        $voided = array_values(Bill::query()->where('is_opening', false)->where('status', BillStatus::Void)->whereNotNull('entry_date')
            ->where('voided_at', '>=', $from->subDay()->toDateString())->orderBy('id')->get(['id'])->map(fn (Bill $bill): string => $bill->id)->all());
        $inRange = [];
        foreach ($voided === [] ? [] : $this->journals->journals(BillApproved::SOURCE_TYPE, $voided, BillApproved::VOID_EVENT) as $id => $journal) {
            if ($journal->entryDate->betweenIncluded($from, $to)) {
                $inRange[] = (string) $id;
            }
        }
        if ($inRange !== []) {
            foreach ($this->lineSums(Bill::query()->whereKey($inRange)->select('id'), $by) as $row) {
                $add($row['group'], 'voided', $row['amount']);
            }
        }

        $figures = [];
        foreach ($groups as $group => $sums) {
            $figures[$group] = ['charged' => $sums['charged'], 'voided' => $sums['voided'], 'bills' => count($bills[$group] ?? [])];
        }

        return $figures;
    }

    /**
     * The lines of the bills $billIds selects, summed per bill and group.
     *
     * @param  Builder<Bill>  $billIds
     * @param  'account'|'supplier'  $by
     * @return list<array{group: string, bill_id: string, amount: Money}>
     */
    private function lineSums(Builder $billIds, string $by): array
    {
        $group = $by === 'account' ? 'bill_lines.expense_account_id' : 'bills.supplier_id';
        $rows = [];
        foreach (BillLine::query()->join('bills', 'bills.id', '=', 'bill_lines.bill_id')->whereIn('bill_lines.bill_id', $billIds)
            ->toBase()->selectRaw("{$group}::text as grp, bill_lines.bill_id::text as bill_id, sum(bill_lines.amount) as amount")
            ->groupBy($group, 'bill_lines.bill_id')->get() as $row) {
            $id = $row->grp ?? null;
            $bill = $row->bill_id ?? null;
            $amount = $row->amount ?? null;
            if (is_string($id) && is_string($bill) && is_numeric($amount)) {
                $rows[] = ['group' => $id, 'bill_id' => $bill, 'amount' => Money::chhetrum((int) $amount)];
            }
        }

        return $rows;
    }
}
