<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries\Schema;

use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Queries\MoneyLineReads;
use App\Platform\Database\Triggers;
use Illuminate\Support\Facades\DB;

/**
 * The trigger behind Contracts\MoneyLineGuard (plan F3a): the Ledger's check of another module's rows that match
 * journal lines, installed on that module's table from its migration. See MoneyLineGuard for the rule.
 */
final class MoneyLineTriggers
{
    public static function name(string $table): string
    {
        return $table.'_within_journal_line';
    }

    public static function install(string $table, string $lineColumn, string $accountColumn, string $sideColumn, string $amountColumn, string $voidedColumn): void
    {
        $grammar = DB::getQueryGrammar();
        [$line, $account, $side, $amount, $voided] = array_map(fn (string $column): string => $grammar->wrap($column), [$lineColumn, $accountColumn, $sideColumn, $amountColumn, $voidedColumn]);
        $name = self::name($table);
        $debit = Side::Debit->value;
        $credit = Side::Credit->value;

        Triggers::install($table, $name, 'after insert', "declare
                entry record;
                taken bigint;
            begin
                perform pg_advisory_xact_lock(hashtext('ledger_money_line:' || new.{$line}::text));
                select l.account_id, l.debit_amount + l.credit_amount as amount,
                        case when l.debit_amount > 0 then '{$debit}' else '{$credit}' end as side,
                        ".MoneyLineReads::CANCELLED." as cancelled
                    into entry
                    from journal_lines l join journals j on j.id = l.journal_id and j.school_id = l.school_id
                    where l.id = new.{$line} and l.school_id = new.school_id;
                if not found then
                    ".self::raise($name, 'a match names a journal line of its own school').'
                end if;
                select coalesce(sum(t.'.$amount.'), 0) into taken from '.$grammar->wrapTable($table).' t
                    where t.'.$line.' = new.'.$line.' and t.school_id = new.school_id and t.'.$voided.' is null;
                '.Triggers::checks([
            ["entry.account_id is distinct from new.{$account}", "{$name}: a match is on its journal line's account"],
            ["entry.side is distinct from new.{$side}::text", "{$name}: a match is on its journal line's side"],
            ['entry.cancelled', "{$name}: a journal line of a reversed journal or of a reversal is not matched"],
            ['taken > entry.amount', "{$name}: a journal line is never matched beyond its amount"],
        ]).'
                return null;
            end');
    }

    private static function raise(string $name, string $message): string
    {
        return Triggers::checks([['true', "{$name}: {$message}"]]);
    }
}
