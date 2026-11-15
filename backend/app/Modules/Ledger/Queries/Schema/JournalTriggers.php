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

    /**
     * Before a line is written: its account is postable and not archived, and the line carries a party exactly when
     * the account has a party kind, and of that kind. The account is held FOR SHARE until the posting commits, so an
     * archive (FOR UPDATE, then a look for lines) and a posting cannot cross (design 5.5, step 9).
     */
    public static function createAccountCheck(): void
    {
        Triggers::install('journal_lines', 'journal_lines_account', 'before insert', Triggers::lockedParentCheck(
            'a.is_postable, a.archived_at, a.party_kind',
            'ledger_accounts a',
            'a.id = new.account_id and a.school_id = new.school_id',
            [
                ['parent.is_postable is not true', 'journal_lines_account_postable: a line posts only to a postable account'],
                ['parent.archived_at is not null', 'journal_lines_account_archived: a line posts only to an account that is not archived'],
                [
                    '(parent.party_kind is null and (new.party_kind is not null or new.party_id is not null)) or (parent.party_kind is not null and (new.party_id is null or new.party_kind is distinct from parent.party_kind))',
                    'journal_lines_party: a line carries a party exactly when its account has a party kind, and of that kind',
                ],
            ],
        ));
    }

    /**
     * Before an account changes: once it has journal lines, it keeps the type, postability, control flag, party kind and
     * money kind they were posted under, and is not archived (ArchiveAccount refuses first, with its own message).
     * Its parent, name and code may change. The lines trigger holds the account FOR SHARE, so this waits for a
     * posting in progress and then sees its lines.
     */
    public static function createPostedAccountGuard(): void
    {
        Triggers::install('ledger_accounts', 'ledger_accounts_posted', 'before update', 'begin
                '.Triggers::checks([[
            '(new.type is distinct from old.type or new.is_postable is distinct from old.is_postable or new.is_control is distinct from old.is_control or new.party_kind is distinct from old.party_kind or new.money_kind is distinct from old.money_kind or (old.archived_at is null and new.archived_at is not null)) and exists (select 1 from journal_lines l where l.school_id = old.school_id and l.account_id = old.id)',
            'ledger_accounts_posted: an account with journal lines keeps its type, postability, control flag, party kind and money kind, and is not archived',
        ]]).'
                return new;
            end');
    }

    /** Removes createPostedAccountGuard's trigger (for its migration's down()). */
    public static function dropPostedAccountGuard(): void
    {
        Triggers::drop('ledger_accounts', 'ledger_accounts_posted');
    }
}
