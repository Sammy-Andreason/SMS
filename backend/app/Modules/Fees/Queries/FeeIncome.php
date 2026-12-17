<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\Models\FeeHead;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Fee income over a range from the subledger (design 8.1, C14), by head or by class, each row dated as its journal
 * is: a charge on its issue day (P1 credits the head's income account), a cancellation on its `effective_on` (P4
 * debits it), a concession on its `effective_on` (P3 debits the head's concession account, a contra income; a plan
 * discount, P23, the same account, counts with them: pilot plan F2.2, R33), and a
 * reversal of either on its own `effective_on`, the other way. Write-offs are not here: P5 debits bad debts, and the
 * income stays. An opening balance's charge (C15: P2 credits opening equity, not income) is not income either, nor
 * is its cancellation (P4 of an opening charge debits opening equity: ruling C14 M2). A charge belongs to its
 * enrolment's class.
 */
final class FeeIncome
{
    /**
     * key (head or class id) => name, charged, cancelled and conceded in the range, in the heads' or classes' order.
     *
     * @return array<string, array{name: string, charged: Money, cancelled: Money, conceded: Money}>
     */
    public static function by(string $by, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = [$from->toDateString(), $to->toDateString()];
        $charges = DB::table('fee_charges as c')->join('enrolments as e', 'e.id', '=', 'c.enrolment_id')
            ->whereBetween('c.issued_on', $range)->where(self::income(...))
            ->selectRaw('c.fee_head_id, e.class_id, c.amount as charged, 0 as cancelled, 0 as conceded');
        $signed = '(case when a.reverses_adjustment_id is null then a.amount else -a.amount end)';
        $adjustments = DB::table('fee_charge_adjustments as a')->join('fee_charges as c', 'c.id', '=', 'a.fee_charge_id')->join('enrolments as e', 'e.id', '=', 'c.enrolment_id')
            ->whereBetween('a.effective_on', $range)->where(self::income(...))
            ->selectRaw("c.fee_head_id, e.class_id, 0 as charged, case when a.kind = ? then {$signed} else 0 end as cancelled, case when a.kind in (?, ?) then {$signed} else 0 end as conceded", [AdjustmentKind::Cancellation->value, AdjustmentKind::Concession->value, AdjustmentKind::PlanDiscount->value]);

        $query = DB::query()->fromSub($charges->unionAll($adjustments), 'x');
        $query = $by === 'class'
            ? $query->join('classes as g', 'g.id', '=', 'x.class_id')->groupBy('g.id', 'g.name', 'g.position')
            : $query->join('fee_heads as g', 'g.id', '=', 'x.fee_head_id')->groupBy('g.id', 'g.name', 'g.position');

        $rows = [];
        foreach ($query->selectRaw('g.id::text as id, g.name, sum(x.charged)::bigint as charged, sum(x.cancelled)::bigint as cancelled, sum(x.conceded)::bigint as conceded')->orderBy('g.position')->orderBy('g.name')->get() as $row) {
            /** @var object{id: string, name: string, charged: int|string, cancelled: int|string, conceded: int|string} $row */
            $rows[$row->id] = ['name' => $row->name, 'charged' => Money::chhetrum((int) $row->charged), 'cancelled' => Money::chhetrum((int) $row->cancelled), 'conceded' => Money::chhetrum((int) $row->conceded)];
        }

        return $rows;
    }

    /**
     * The charges (`c`) that are income, and whose adjustments are: all but an opening balance's (simplify C15 #19).
     */
    private static function income(QueryBuilder $charges): void
    {
        $charges->where('c.source', '!=', ChargeSource::Opening->value);
    }

    /**
     * Every head's income and concession account, by head id (archived heads too: their charges are still income).
     *
     * @return array<string, array{income: string, concession: string}>
     */
    public static function accounts(): array
    {
        $accounts = [];
        foreach (FeeHead::query()->orderBy('position')->get(['id', 'income_account_id', 'concession_account_id']) as $head) {
            $accounts[$head->id] = ['income' => $head->income_account_id, 'concession' => $head->concession_account_id];
        }

        return $accounts;
    }
}
