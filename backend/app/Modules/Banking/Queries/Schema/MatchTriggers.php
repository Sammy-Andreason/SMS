<?php

declare(strict_types=1);

namespace App\Modules\Banking\Queries\Schema;

use App\Modules\Ledger\Contracts\Side;
use App\Platform\Database\Triggers;

/**
 * Banking's own trigger on `bank_matches` (plan F3a; design 5.2 "a statement line and a journal line are not
 * over-matched", Review Focus 3), on Banking's tables only; the journal side is the Ledger's (MoneyLineGuard).
 */
final class MatchTriggers
{
    /** The guard of a statement line's matches, and the name its refusals carry. */
    public const string WITHIN = 'bank_matches_within';

    /**
     * After a match is written: the bank's details row is locked FOR UPDATE (lock order step 5, as every matching
     * Action takes it first through EnsureBankAccounts::lockOne(); statement lines are insert-only and are never
     * locked), then it is refused unless its statement line is a line of its own school on that bank, the match names
     * the bank's ledger account, it is on the side the line's money goes (money in is a debit on the bank), and the
     * line's matches not voided (stale ones and proposals included) add up to no more than its amount. Nothing of
     * another school is ever read: each row is looked for with the match's own school.
     */
    public static function within(): void
    {
        $debit = Side::Debit->value;
        $credit = Side::Credit->value;
        $name = self::WITHIN;

        Triggers::install('bank_matches', $name, 'after insert', 'declare
                bank record;
                line record;
                taken bigint;
            begin
                select b.ledger_account_id into bank from bank_accounts b where b.id = new.bank_account_id and b.school_id = new.school_id for update;
                if not found then
                    '.Triggers::raise("{$name}: a match is on a bank account of its own school")."
                end if;
                select l.bank_account_id, l.money_in_amount + l.money_out_amount as amount,
                        case when l.money_in_amount > 0 then '{$debit}' else '{$credit}' end as side
                    into line
                    from bank_statement_lines l where l.id = new.bank_statement_line_id and l.school_id = new.school_id;
                if not found then
                    ".Triggers::raise("{$name}: a match is of a statement line of its own school").'
                end if;
                select coalesce(sum(m.amount), 0) into taken from bank_matches m
                    where m.bank_statement_line_id = new.bank_statement_line_id and m.school_id = new.school_id and m.voided_at is null;
                '.Triggers::checks([
            ['line.bank_account_id is distinct from new.bank_account_id', "{$name}: a match is on its statement line's bank account"],
            ['bank.ledger_account_id is distinct from new.ledger_account_id', "{$name}: a match is on its bank's ledger account"],
            ['line.side is distinct from new.side', "{$name}: a match goes the way its statement line's money goes"],
            ['taken > line.amount', "{$name}: a statement line is never matched beyond its amount"],
        ]).'
                return null;
            end');
    }

    /** The guard of a line set aside, and the name its refusal carries. */
    public const string NOT_SET_ASIDE = 'bank_matches_within_set_aside';

    /**
     * After a match is written (phase F wave C, beside within(), whose name sorts first, so the bank's details row is
     * already held FOR UPDATE, as SetLineAside and VoidLineSetAside hold it): refused while its statement line is set
     * aside (a standing BankLineSetAside, review I-4), as MatchByHand refuses it, so a raw writer cannot match one either.
     * Read with the match's own school.
     */
    public static function notSetAside(): void
    {
        $name = self::NOT_SET_ASIDE;

        Triggers::install('bank_matches', $name, 'after insert', 'begin
                if exists (select 1 from bank_line_set_asides sa where sa.bank_statement_line_id = new.bank_statement_line_id
                        and sa.school_id = new.school_id and sa.voided_at is null) then
                    '.Triggers::raise("{$name}: a statement line set aside is not matched").'
                end if;
                return null;
            end');
    }

    /** The guard of a voided match, and the name its refusal carries. */
    public const string VOID_FINAL = 'bank_matches_void_final';

    /**
     * Before a match changes (fix round 1, review minor 4): once voided, its status stays as it was, so a proposal
     * turned down is never confirmed afterwards. The freeze trigger lets a proposal move to confirmed and the void
     * columns be set; this closes moving after the void.
     */
    public static function voidFinal(): void
    {
        $name = self::VOID_FINAL;

        Triggers::install('bank_matches', $name, 'before update', 'begin
                '.Triggers::checks([['old.voided_at is not null and new.status is distinct from old.status', "{$name}: a voided match keeps its status"]]).'
                return new;
            end');
    }
}
