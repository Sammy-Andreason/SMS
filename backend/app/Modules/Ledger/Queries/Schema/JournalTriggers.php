<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries\Schema;

use App\Platform\Database\Triggers;

/**
 * The ledger's own triggers (ARCHITECTURE 4.2, design 5.1), which only the ledger needs, so they live here and not as
 * Blueprint macros (plan, Raw SQL). The migrations install them through Platform\Database\Triggers.
 */
final class JournalTriggers
{
    /**
     * The deferred check that a journal has two lines or more, that balance and add up to its total (linesSumTo on
     * journal_lines). The Poster sets it immediate after writing its lines, then deferred again, so a second posting
     * in the same transaction is checked at its own call too.
     */
    public const string BALANCE = 'journal_lines_sum';

    /**
     * Before a journal is written: its entry date lies in its period, the period is of its year, and it is open. The
     * period is held FOR SHARE until the posting commits, so a close (FOR UPDATE) waits for the posting, and a
     * posting that waited for a close reads the period closed (design 5.5, step 7).
     */
    public static function createPeriodCheck(): void
    {
        Triggers::install('journals', 'journals_period', 'before insert', Triggers::lockedParentCheck(
            'p.fiscal_year_id, p.starts_on, p.ends_on, p.status',
            'fiscal_periods p',
            'p.id = new.fiscal_period_id and p.school_id = new.school_id',
            [
                ['parent.fiscal_year_id is distinct from new.fiscal_year_id', "journals_period_year: the period is not of the journal's financial year"],
                ['new.entry_date is null or new.entry_date < parent.starts_on or new.entry_date > parent.ends_on', "journals_period_dates: the entry date is outside the journal's period"],
                ["parent.status is distinct from 'open'", "journals_period_closed: the journal's period is closed"],
            ],
        ));
    }

    /** The system key of 3100 Accumulated surplus, posted only by an opening journal or the reversal of one (N11). */
    public const string ACCUMULATED_SURPLUS = 'ledger.accumulated_surplus';

    /**
     * Before a line is written: its account is postable and not archived, the line carries a party exactly when
     * the account has a party kind, and of that kind, and a line on accumulated surplus belongs to an opening journal
     * or the reversal of one (the Poster refuses first, with its own message; this holds whatever spelling of the
     * account's id got past it). The account is held FOR SHARE until the posting commits, so an archive (FOR UPDATE,
     * then a look for lines) and a posting cannot cross (design 5.5, step 9). The journal is read plainly: the app
     * role cannot row-lock an insert-only table, and it is this transaction's own row anyway.
     */
    public static function createAccountCheck(): void
    {
        Triggers::install('journal_lines', 'journal_lines_account', 'before insert', Triggers::lockedParentCheck(
            'a.is_postable, a.archived_at, a.party_kind, a.system_key',
            'ledger_accounts a',
            'a.id = new.account_id and a.school_id = new.school_id',
            [
                ['parent.is_postable is not true', 'journal_lines_account_postable: a line posts only to a postable account'],
                ['parent.archived_at is not null', 'journal_lines_account_archived: a line posts only to an account that is not archived'],
                [
                    '(parent.party_kind is null and (new.party_kind is not null or new.party_id is not null)) or (parent.party_kind is not null and (new.party_id is null or new.party_kind is distinct from parent.party_kind))',
                    'journal_lines_party: a line carries a party exactly when its account has a party kind, and of that kind',
                ],
                [
                    "parent.system_key is not distinct from '".self::ACCUMULATED_SURPLUS."' and not exists (".self::OPENING_OR_ITS_REVERSAL.')',
                    'journal_lines_surplus: accumulated surplus is posted only by an opening journal or the reversal of one',
                ],
            ],
        ));
    }

    /** The line's journal is an opening one, or the reversal of one. */
    private const string OPENING_OR_ITS_REVERSAL = "select 1 from journals j
        left join journals o on o.id = j.reverses_journal_id and o.school_id = j.school_id
        where j.id = new.journal_id and j.school_id = new.school_id and (j.kind = 'opening' or (j.kind = 'reversal' and o.kind = 'opening'))";

    /**
     * Before an account changes: once it has journal lines, it keeps the type, postability, control flag, party kind,
     * money kind and system key they were posted under (a module finds its account by the key), and is not archived (ArchiveAccount refuses first, with its own message).
     * Its parent, name and code may change. The lines trigger holds the account FOR SHARE, so this waits for a
     * posting in progress and then sees its lines.
     */
    public static function createPostedAccountGuard(): void
    {
        Triggers::install('ledger_accounts', 'ledger_accounts_posted', 'before update', 'begin
                '.Triggers::checks([[
            '(new.type is distinct from old.type or new.is_postable is distinct from old.is_postable or new.is_control is distinct from old.is_control or new.party_kind is distinct from old.party_kind or new.money_kind is distinct from old.money_kind or new.system_key is distinct from old.system_key or (old.archived_at is null and new.archived_at is not null)) and exists (select 1 from journal_lines l where l.school_id = old.school_id and l.account_id = old.id)',
            'ledger_accounts_posted: an account with journal lines keeps its type, postability, control flag, party kind, money kind and system key, and is not archived',
        ]]).'
                return new;
            end');
    }

    /**
     * Before a mapping changes or goes: once the account it points at has journal lines, it keeps its key and its
     * account, and stays (M4): a re-pointed `fees.receivable` would split a control account between two accounts.
     * The lines trigger holds the account FOR SHARE, so this waits for a posting in progress and then sees its lines.
     */
    public static function createPostedMappingGuard(): void
    {
        Triggers::install('ledger_account_mappings', 'ledger_account_mappings_posted', 'before update or delete', 'begin
                '.Triggers::checks([[
            "(tg_op = 'DELETE' or new.account_id is distinct from old.account_id or new.mapping_key is distinct from old.mapping_key) and exists (select 1 from journal_lines l where l.school_id = old.school_id and l.account_id = old.account_id)",
            'ledger_account_mappings_posted: a mapping whose account has journal lines keeps its key and account',
        ]]).'
                return case when tg_op = \'DELETE\' then old else new end;
            end');
    }

    /** Removes createPostedMappingGuard's trigger (for its migration's down()). */
    public static function dropPostedMappingGuard(): void
    {
        Triggers::drop('ledger_account_mappings', 'ledger_account_mappings_posted');
    }

    /**
     * Before an account changes: a system key, once set, never changes or goes, lines or not (ApplyChartTemplate sets
     * it on insert; an account with none may be given one). The Poster and the lines trigger find accumulated
     * surplus by its key, so a 3100 whose key was cleared before the opening journal would take a normal journal.
     */
    public static function createSystemKeyGuard(): void
    {
        Triggers::install('ledger_accounts', 'ledger_accounts_system_key', 'before update', 'begin
                '.Triggers::checks([[
            'old.system_key is not null and new.system_key is distinct from old.system_key',
            'ledger_accounts_system_key: an account keeps its system key once it has one',
        ]]).'
                return new;
            end');
    }

    /** Removes createSystemKeyGuard's trigger (for its migration's down()). */
    public static function dropSystemKeyGuard(): void
    {
        Triggers::drop('ledger_accounts', 'ledger_accounts_system_key');
    }

    /** Removes createPostedAccountGuard's trigger (for its migration's down()). */
    public static function dropPostedAccountGuard(): void
    {
        Triggers::drop('ledger_accounts', 'ledger_accounts_posted');
    }
}
