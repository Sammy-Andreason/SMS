<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries\Schema;

use App\Platform\Database\BlueprintMacros;
use Illuminate\Support\Facades\DB;

/**
 * The ledger's own triggers (ARCHITECTURE 4.2, design 5.1), which only the ledger needs, so they live here and not
 * as Blueprint macros (plan, Raw SQL). The migrations call them on their own connection (the owner's).
 *
 * Each trigger reads its parent row as the writer does (SECURITY INVOKER, under RLS) and locks it FOR SHARE, then
 * checks what it read: a row it waited for is checked as committed, never as it was before the wait. A parent it
 * cannot see (another school's, or none) is left to the composite foreign key and RLS, which refuse with their own
 * errors. Each refusal is raised as `<name>: ...`, so Violation names it; no message carries a value.
 */
final class JournalTriggers
{
    /** The deferred check that a journal's lines balance and add up to its total (linesSumTo on journal_lines). */
    public const string BALANCE = 'journal_lines_sum';

    /**
     * BEFORE INSERT on journals: the entry date lies in the journal's period, the period is of the journal's year,
     * and it is open. The period row is held FOR SHARE until the posting commits, so a close (FOR UPDATE) waits for
     * the posting, and a posting that waited for a close reads the period closed and is refused.
     */
    public static function createPeriodCheck(): void
    {
        self::create('journals', 'journals_period', '
            declare
                period record;
            begin
                select p.fiscal_year_id, p.starts_on, p.ends_on, p.status into period
                    from fiscal_periods p where p.id = new.fiscal_period_id and p.school_id = new.school_id
                    for share;
                if not found then
                    return new;
                end if;
                if period.fiscal_year_id is distinct from new.fiscal_year_id then
                    '.BlueprintMacros::raiseFor('journals_period_year: the period is not of the journal\'s financial year', 'check_violation').'
                end if;
                if new.entry_date is null or new.entry_date < period.starts_on or new.entry_date > period.ends_on then
                    '.BlueprintMacros::raiseFor('journals_period_dates: the entry date is outside the journal\'s period', 'check_violation').'
                end if;
                if period.status is distinct from \'open\' then
                    '.BlueprintMacros::raiseFor('journals_period_closed: the journal\'s period is closed', 'check_violation').'
                end if;
                return new;
            end');
    }

    /**
     * BEFORE INSERT on journal_lines: the account is postable and not archived, and the line carries a party exactly
     * when the account has a party kind, and of that kind. The account row is held FOR SHARE until the posting
     * commits, so ArchiveAccount (FOR UPDATE, then a look for lines) and a posting cannot cross.
     */
    public static function createAccountCheck(): void
    {
        self::create('journal_lines', 'journal_lines_account', '
            declare
                account record;
            begin
                select a.is_postable, a.archived_at, a.party_kind into account
                    from ledger_accounts a where a.id = new.account_id and a.school_id = new.school_id
                    for share;
                if not found then
                    return new;
                end if;
                if account.is_postable is not true then
                    '.BlueprintMacros::raiseFor('journal_lines_account_postable: a line posts only to a postable account', 'check_violation').'
                end if;
                if account.archived_at is not null then
                    '.BlueprintMacros::raiseFor('journal_lines_account_archived: a line posts only to an account that is not archived', 'check_violation').'
                end if;
                if (account.party_kind is null and (new.party_kind is not null or new.party_id is not null))
                    or (account.party_kind is not null and (new.party_id is null or new.party_kind is distinct from account.party_kind)) then
                    '.BlueprintMacros::raiseFor('journal_lines_party: a line carries a party exactly when its account has a party kind, and of that kind', 'check_violation').'
                end if;
                return new;
            end');
    }

    /** The function $name and its BEFORE INSERT row trigger on $table (`create or replace`: migrate:fresh keeps functions). */
    private static function create(string $table, string $name, string $body): void
    {
        DB::statement("create or replace function \"{$name}\"() returns trigger language plpgsql as \$body\${$body}\$body\$");
        DB::statement("drop trigger if exists \"{$name}\" on \"{$table}\"");
        DB::statement("create trigger \"{$name}\" before insert on \"{$table}\" for each row execute function \"{$name}\"()");
    }
}
