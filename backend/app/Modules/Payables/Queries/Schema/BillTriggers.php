<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries\Schema;

use App\Modules\Payables\BillStatus;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;

/**
 * The triggers of supplier bills (plan E2a, M8), installed by their migration through Platform\Database\Triggers.
 */
final class BillTriggers
{
    /** The guard of a bill's lines, and the name its refusal carries. */
    public const string LINES = 'bill_lines_open_bill';

    /** The guard of a rejected bill, and the name its refusal carries. */
    public const string REJECTED = 'bills_rejected_final';

    /**
     * Before a bill's line is written, changed or removed: its bill (the old row's and the new row's) is still a
     * `draft`. SaveBill rewrites the lines of a draft only; once it is submitted, decided or void they stay as they
     * were (the bill row itself is held by its freeze and decision triggers). The bill is read as the writer reads it
     * (under RLS) and held FOR SHARE, so a submit or an approval (FOR UPDATE on the bill) and a rewrite cannot cross.
     * A bill it cannot see (another school's) lets the row through to the foreign key and RLS.
     */
    public static function linesOfOpenBill(): void
    {
        Triggers::install('bill_lines', self::LINES, 'before insert or update or delete', "declare
                bill_status text;
            begin
                if tg_op <> 'INSERT' then
                    ".self::openCheck('old')."
                end if;
                if tg_op <> 'DELETE' then
                    ".self::openCheck('new')."
                end if;
                return case when tg_op = 'DELETE' then old else new end;
            end");
    }

    /**
     * Before a bill changes: not if it was rejected (plan M8: a rejected bill is final, corrected by a copy). The freeze
     * trigger would let a rejected row exit to `void` with its void details; only an approved bill is ever voided (E2b),
     * so this refuses every update of a rejected bill, its void columns included.
     */
    public static function rejectedFinal(): void
    {
        $rejected = BillStatus::Rejected->value;

        Triggers::install('bills', self::REJECTED, 'before update', 'begin
                '.Triggers::checks([[
            "old.status = '{$rejected}'",
            self::REJECTED.': a rejected bill never changes',
        ]]).'
                return new;
            end');
    }

    /** The check of one line row ($row: `old` or `new`): its bill, if this school's, is still a draft. */
    private static function openCheck(string $row): string
    {
        $draft = BillStatus::Draft->value;

        return "select b.status into bill_status from bills b where b.id = {$row}.bill_id and b.school_id = {$row}.school_id for share;
                    if found and bill_status is distinct from '{$draft}' then
                        ".BlueprintMacros::raiseFor(self::LINES.': a line changes only while its bill is a draft', 'check_violation').'
                    end if;';
    }
}
