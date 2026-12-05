<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Postings;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * The database half of design 5.1, attempted as sms_app (the default connection): each write here is one the
 * Poster (B4) would never make, and the database refuses it on its own.
 */

/**
 * A journal of $total chhetrum in $period, dated its first day unless $overrides say otherwise.
 *
 * @param  array<string, mixed>  $overrides
 */
function journalIn(FiscalPeriod $period, int $total, array $overrides = []): Journal
{
    return Journal::factory()->forPeriod($period)->numbered()->create(['total_amount' => Money::chhetrum($total), ...$overrides]);
}

/**
 * Line $no of $journal on the account with $code.
 *
 * @param  array<string, mixed>  $overrides
 */
function lineOf(Journal $journal, int $no, string $code, int $debit, int $credit, array $overrides = []): JournalLine
{
    return JournalLine::factory()->create([
        'journal_id' => $journal->id,
        'line_no' => $no,
        'account_id' => LedgerChart::account($code)->id,
        'debit_amount' => Money::chhetrum($debit),
        'credit_amount' => Money::chhetrum($credit),
        ...$overrides,
    ]);
}

/**
 * A balanced journal of Nu. 1 in $period: cash on hand debited, miscellaneous fee income credited.
 *
 * @param  array<string, mixed>  $overrides
 */
function balancedJournalIn(FiscalPeriod $period, array $overrides = []): Journal
{
    $journal = journalIn($period, 100, $overrides);
    lineOf($journal, 1, '1010', 100, 0);
    lineOf($journal, 2, '4090', 0, 100);

    return $journal;
}

it('rejects an unbalanced journal inside the posting call', function (): void {
    [$january] = booksOf(School::factory()->create());
    $immediate = fn () => DB::statement('set constraints '.JournalTriggers::BALANCE.' immediate');

    // Debits and credits differ: refused at the SET CONSTRAINTS the Poster runs, not only at commit.
    expectViolation(function () use ($january, $immediate): void {
        $journal = journalIn($january, 100);
        lineOf($journal, 1, '1010', 100, 0);
        lineOf($journal, 2, '4090', 0, 90);
        $immediate();
    }, 'journal_lines_sum');

    // Debits equal credits, but not the journal's total.
    expectViolation(function () use ($january, $immediate): void {
        $journal = journalIn($january, 100);
        lineOf($journal, 1, '1010', 90, 0);
        lineOf($journal, 2, '4090', 0, 90);
        $immediate();
    }, 'journal_lines_sum');

    // Three lines that add up are a journal; the check passes at the same point and at commit.
    DB::transaction(function () use ($january, $immediate): void {
        $journal = journalIn($january, 300);
        lineOf($journal, 1, '1010', 200, 0);
        lineOf($journal, 2, '1100', 100, 0);
        lineOf($journal, 3, '4090', 0, 300);
        $immediate();
        runDeferredChecks();
    });
    expect(Journal::query()->count())->toBe(1)
        ->and(JournalLine::query()->count())->toBe(3);

    // A total of nothing is no journal.
    expectViolation(fn () => journalIn($january, 0), 'journals_total_amount_sign');
});

it('rejects a journal with fewer than two lines', function (): void {
    [$january] = booksOf(School::factory()->create());

    // No line at all: the journal's own deferred check refuses it, under the same constraint name.
    expectViolation(fn () => journalIn($january, 100), 'journal_lines_sum_count', atCommit: true);
    expectViolation(function () use ($january): void {
        journalIn($january, 100);
        DB::statement('set constraints '.JournalTriggers::BALANCE.' immediate');
    }, 'journal_lines_sum_count');

    // One line, however it is drawn.
    expectViolation(function () use ($january): void {
        lineOf(journalIn($january, 100), 1, '1010', 100, 0);
    }, 'journal_lines_sum_count', atCommit: true);

    expect(Journal::query()->count())->toBe(0);
});

it('rejects a line with both sides or neither', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('a one-line journal is kept, unbalanced, to show the lines CHECK');
    [$january] = booksOf(School::factory()->create());
    $journal = journalIn($january, 100);

    expectViolation(fn () => lineOf($journal, 1, '1010', 100, 100), 'journal_lines_one_side');
    expectViolation(fn () => lineOf($journal, 1, '1010', 0, 0), 'journal_lines_one_side');
    expectViolation(fn () => lineOf($journal, 1, '1010', -100, 0), 'journal_lines_debit_amount_sign');
    expectViolation(fn () => lineOf($journal, 1, '1010', 0, -100), 'journal_lines_credit_amount_sign');

    // Two lines may not share a number in one journal.
    lineOf($journal, 1, '1010', 100, 0);
    expectViolation(fn () => lineOf($journal, 1, '4090', 0, 100), 'journal_lines_school_id_journal_id_line_no_unique');
});

it('cannot update or delete a journal or a line', function (): void {
    [$january] = booksOf(School::factory()->create());
    $journal = balancedJournalIn($january);

    // The app role holds no UPDATE, DELETE or TRUNCATE grant on either table.
    foreach (['journals', 'journal_lines'] as $table) {
        foreach (["update {$table} set updated_at = now()", "delete from {$table}", "truncate {$table}"] as $sql) {
            expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
        }
    }

    // Through the models, the same.
    expect(fn () => DB::transaction(fn () => $journal->forceFill(['description' => 'Changed'])->save()))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => $journal->lines()->firstOrFail()->delete()))->toThrow(QueryException::class, 'permission denied');

    // The owner is refused too, by the insert-only triggers. (Not TRUNCATE here: it would wait for this test's own
    // open transaction, which holds the tables.)
    $owner = DB::connection('pgsql_owner');
    foreach (['journals', 'journal_lines'] as $table) {
        foreach (["update {$table} set updated_at = now()", "delete from {$table}"] as $sql) {
            $thrown = null;
            try {
                $owner->transaction(fn () => $owner->statement($sql));
            } catch (QueryException $e) {
                $thrown = $e;
            }
            expect($thrown?->getMessage())->toContain("{$table}_insert_only: rows of {$table} never change");
        }
    }

    expect(Journal::query()->sole()->description)->toBe('A factory journal')
        ->and(JournalLine::query()->count())->toBe(2);
});

it('refuses a second reversal of the same journal', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('a reversal is written by hand that does not mirror its journal');
    [$january] = booksOf(School::factory()->create());
    $original = balancedJournalIn($january);

    $reversal = ['kind' => JournalKind::Reversal, 'reverses_journal_id' => $original->id];
    balancedJournalIn($january, $reversal);
    expectViolation(fn () => balancedJournalIn($january, $reversal), 'journals_school_id_reverses_journal_id_unique');

    // A reversal names the journal it reverses, and only a reversal does; none reverses itself.
    expectViolation(fn () => balancedJournalIn($january, ['kind' => JournalKind::Reversal]), 'journals_reversal_reverses');
    expectViolation(fn () => balancedJournalIn($january, ['reverses_journal_id' => $original->id]), 'journals_reversal_reverses');
    $own = (string) Str::uuid7();
    expectViolation(fn () => balancedJournalIn($january, ['id' => $own, 'kind' => JournalKind::Reversal, 'reverses_journal_id' => $own]), 'journals_reversal_reverses');
});

it('rejects a journal dated in a closed period', function (): void {
    $school = School::factory()->create();
    [$january, $february] = booksOf($school);
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    ActsInSchool::signedIn($school, $accountant);
    $january = app(ClosePeriod::class)->handle($january);

    expectViolation(fn () => balancedJournalIn($january), 'journals_period_closed');

    // The date lies in the period it names, and the period in the year the journal names.
    expectViolation(fn () => balancedJournalIn($february, ['entry_date' => '2027-01-31']), 'journals_period_dates');
    expectViolation(fn () => balancedJournalIn($february, ['entry_date' => '2027-03-01']), 'journals_period_dates');
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2028-01-01'));
    $next = FiscalYear::query()->where('starts_on', '2028-01-01')->firstOrFail();
    expectViolation(fn () => balancedJournalIn($february, ['fiscal_year_id' => $next->id]), 'journals_period_year');
    balancedJournalIn($february, ['entry_date' => '2027-02-28']);

    // Reopened, the month takes journals again.
    ActsInSchool::signedIn($school, $principal);
    $january = app(ReopenPeriod::class)->handle($january, 'A receipt was missed');
    balancedJournalIn($january);

    expect(Journal::query()->count())->toBe(2);
});

/*
 * Two connections, outside the test's wrapping transaction (verify at build: the journals trigger's share lock on
 * the period works under sms_app's grants). The other process closes January and holds its transaction open. This
 * connection's journal waits in the trigger's FOR SHARE on the period row, then reads the period as committed,
 * closed, and is refused: a posting never slips into a month being closed.
 */
it('waits for a close in progress and then refuses the journal', function (): void {
    $school = null;
    $holder = null;
    $user = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        [$january] = booksOf($school);

        $holder = RaceHolder::start('ledger_period_race_holder', <<<'PHP'
            $pdo->prepare("update fiscal_periods set status = 'closed', closed_at = now(), closed_by_user_id = ? where id = ?")
                ->execute([$c['user'], $c['period']]);
            echo 'closing';
            PHP, ['school' => $school->id, 'period' => $january->id, 'user' => $user->id]);

        $started = microtime(true);
        expectViolation(fn () => balancedJournalIn($january), 'journals_period_closed');
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('closing')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(Journal::query()->count())->toBe(0);
    } finally {
        $holder?->close();
        RaceConnection::close($school, function (): void {
            FiscalPeriod::query()->get()->each(fn (FiscalPeriod $period) => $period->delete());
            FiscalYear::query()->get()->each(fn (FiscalYear $year) => $year->delete());
            DB::table('ledger_account_mappings')->delete();
            DB::table('ledger_accounts')->whereNotNull('parent_id')->delete();
            DB::table('ledger_accounts')->delete();
        });
        $user?->delete();
    }
});

it('rejects a line on a group, archived or other-school account', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('a journal is kept with no lines, which the commit would refuse');
    booksOf(School::factory()->create());
    $otherCash = LedgerChart::account('1010')->id;

    $school = School::factory()->create();
    [$january] = booksOf($school);
    ActsInSchool::accountant($school);
    app(ArchiveAccount::class)->handle(LedgerChart::account('1300'));
    $journal = journalIn($january, 100);

    expectViolation(fn () => lineOf($journal, 1, '1000', 100, 0), 'journal_lines_account_postable');
    expectViolation(fn () => lineOf($journal, 1, '1300', 100, 0), 'journal_lines_account_archived');
    // Another school's account is no account of this school's chart: the composite foreign key refuses it.
    expectViolation(fn () => lineOf($journal, 1, '1010', 100, 0, ['account_id' => $otherCash]), 'journal_lines_school_id_account_id_foreign');

    expect(JournalLine::query()->count())->toBe(0);
});

it('keeps a posted account as it was posted', function (): void {
    [$january] = booksOf(School::factory()->create());
    balancedJournalIn($january);
    $cash = fn (): LedgerAccount => LedgerChart::account('1010');

    // Lines on it: its type, postability and party kind stay, and it is not archived, even by a write round the Action.
    expectViolation(fn () => $cash()->forceFill(['is_postable' => false])->save(), 'ledger_accounts_posted');
    expectViolation(fn () => $cash()->forceFill(['type' => AccountType::Liability])->save(), 'ledger_accounts_posted');
    expectViolation(fn () => $cash()->forceFill(['is_control' => true, 'party_kind' => PartyKind::Student])->save(), 'ledger_accounts_posted');
    expectViolation(fn () => $cash()->forceFill(['archived_at' => now()])->save(), 'ledger_accounts_posted');

    // Its name and code may change; an account never posted to changes freely.
    $cash()->forceFill(['name' => 'Cash in the office', 'code' => '1011'])->save();
    LedgerChart::account('1400')->forceFill(['is_postable' => false, 'type' => AccountType::Liability])->save();
    LedgerChart::account('1300')->forceFill(['archived_at' => now()])->save();

    expect(LedgerChart::account('1011')->name)->toBe('Cash in the office')
        ->and(LedgerChart::account('1011')->is_postable)->toBeTrue()
        ->and(LedgerChart::account('1400')->is_postable)->toBeFalse();
});

/**
 * A journal of Nu. 1 in $period from opening balance equity to accumulated surplus.
 *
 * @param  array<string, mixed>  $overrides
 */
function surplusJournalIn(FiscalPeriod $period, array $overrides): Journal
{
    $journal = journalIn($period, 100, $overrides);
    lineOf($journal, 1, '3900', 100, 0);
    lineOf($journal, 2, '3100', 0, 100);

    return $journal;
}

it('refuses a line on accumulated surplus outside an opening journal or the reversal of one, for any writer', function (): void {
    [$january] = booksOf(School::factory()->create());

    // Written round the Poster: the trigger is the check that does not depend on how an id was spelt (N11).
    expectViolation(fn () => surplusJournalIn($january, []), 'journal_lines_surplus');
    expectViolation(fn () => surplusJournalIn($january, ['kind' => JournalKind::Manual]), 'journal_lines_surplus');
    $normal = balancedJournalIn($january);
    expectViolation(fn () => surplusJournalIn($january, ['kind' => JournalKind::Reversal, 'reverses_journal_id' => $normal->id]), 'journal_lines_surplus');

    $opening = surplusJournalIn($january, ['kind' => JournalKind::Opening]);
    $reversal = journalIn($january, 100, ['kind' => JournalKind::Reversal, 'reverses_journal_id' => $opening->id]);
    lineOf($reversal, 1, '3100', 100, 0);
    lineOf($reversal, 2, '3900', 0, 100);
    runDeferredChecks();

    expect(JournalLine::query()->where('account_id', LedgerChart::account('3100')->id)->count())->toBe(2);
});

it('keeps an account\'s system key from the day it is made, so 3100 cannot lose its key before the opening', function (): void {
    booksOf(School::factory()->create());
    $surplus = LedgerChart::account('3100');

    // The probe: with its key cleared before any journal, a normal journal to 3100 would pass the Poster and the
    // lines trigger, which both find accumulated surplus by its key. So a key, once set, never changes or goes.
    expectViolation(fn () => $surplus->fresh()?->forceFill(['system_key' => null])->save(), 'ledger_accounts_system_key');
    expectViolation(fn () => $surplus->fresh()?->forceFill(['system_key' => 'tests.other'])->save(), 'ledger_accounts_system_key');
    expectViolation(fn () => LedgerChart::account('1000')->forceFill(['system_key' => null])->save(), 'ledger_accounts_system_key');
    expect(refusedWith(fn () => Postings::post(Postings::request([Postings::line('3900', Side::Debit, 100), Postings::line('3100', Side::Credit, 100)]))))->toBe('form|ledger.surplus_opening_only');

    // An account with no key may be given one (the template sets them when it makes the accounts).
    LedgerChart::account('1300')->forceFill(['system_key' => 'tests.given'])->save();
    expect(LedgerChart::account('1300')->system_key)->toBe('tests.given');
});

it('keeps a posted account\'s system key, and the account a mapping points at once it has lines', function (): void {
    [$january] = booksOf(School::factory()->create());
    $receivable = fn (): AccountMapping => AccountMapping::query()->where('mapping_key', 'fees.receivable')->sole();
    $other = LedgerChart::account('1400');

    // Before any line, a mapping may be pointed elsewhere, and a system key moved.
    $receivable()->forceFill(['account_id' => $other->id])->save();
    $receivable()->forceFill(['account_id' => LedgerChart::account('1200')->id])->save();
    LedgerChart::account('1300')->forceFill(['system_key' => 'tests.moved'])->save();

    $journal = journalIn($january, 100);
    lineOf($journal, 1, '1200', 100, 0, ['party_kind' => PartyKind::Student, 'party_id' => (string) Str::uuid7()]);
    lineOf($journal, 2, '4090', 0, 100);

    // Re-pointed after lines, fees.receivable would split the control account between two (M4).
    expectViolation(fn () => $receivable()->forceFill(['account_id' => $other->id])->save(), 'ledger_account_mappings_posted');
    expectViolation(fn () => $receivable()->forceFill(['mapping_key' => 'tests.renamed'])->save(), 'ledger_account_mappings_posted');
    expectViolation(fn () => $receivable()->delete(), 'ledger_account_mappings_posted');
    expectViolation(fn () => LedgerChart::account('4090')->forceFill(['system_key' => 'tests.moved_again'])->save(), 'ledger_accounts_posted');
    expectViolation(fn () => LedgerChart::account('4090')->forceFill(['system_key' => null])->save(), 'ledger_accounts_posted');

    // A mapping of an account with no lines still moves.
    $advance = AccountMapping::query()->where('mapping_key', 'fees.advance')->sole();
    $advance->forceFill(['account_id' => $advance->account_id])->save();
    expect($receivable()->account_id)->toBe(LedgerChart::account('1200')->id);
});

it('rejects a receivable line with no student', function (): void {
    [$january] = booksOf(School::factory()->create());
    $journal = journalIn($january, 100);
    $student = ['party_kind' => PartyKind::Student, 'party_id' => (string) Str::uuid7()];

    // Fees receivable (1200) is a student control account: each line names its student, and only a student.
    expectViolation(fn () => lineOf($journal, 1, '1200', 100, 0), 'journal_lines_party');
    expectViolation(fn () => lineOf($journal, 1, '1200', 100, 0, ['party_kind' => PartyKind::Supplier, 'party_id' => (string) Str::uuid7()]), 'journal_lines_party');
    expectViolation(fn () => lineOf($journal, 1, '1200', 100, 0, ['party_kind' => PartyKind::Student]), 'journal_lines_party');
    expectViolation(fn () => lineOf($journal, 1, '1200', 100, 0, ['party_id' => (string) Str::uuid7()]), 'journal_lines_party');
    // An account without a party kind takes no party.
    expectViolation(fn () => lineOf($journal, 1, '4090', 0, 100, $student), 'journal_lines_party');
    expectViolation(fn () => lineOf($journal, 1, '4090', 0, 100, ['party_id' => (string) Str::uuid7()]), 'journal_lines_party');

    lineOf($journal, 1, '1200', 100, 0, $student);
    lineOf($journal, 2, '4090', 0, 100);
    runDeferredChecks();

    expect(JournalLine::query()->where('account_id', LedgerChart::account('1200')->id)->sole()->party_kind)->toBe(PartyKind::Student);
});

it('refuses a second journal for the same source event', function (): void {
    [$january] = booksOf(School::factory()->create());
    $source = ['source_type' => 'fees.payment', 'source_id' => (string) Str::uuid7(), 'source_event' => 'recorded'];

    $first = balancedJournalIn($january, $source);
    expectViolation(fn () => balancedJournalIn($january, $source), 'journals_school_id_source_type_source_id_source_event_unique');

    // Another event of the same source is its own journal; a journal number is used once in a year.
    balancedJournalIn($january, [...$source, 'source_event' => 'voided']);
    expectViolation(fn () => balancedJournalIn($january, ['journal_no' => $first->journal_no]), 'journals_school_id_fiscal_year_id_journal_no_unique');

    // Another school may use the same source key and number.
    $other = School::factory()->create();
    [$othersJanuary] = booksOf($other);
    balancedJournalIn($othersJanuary, [...$source, 'journal_no' => $first->journal_no]);
    expect(Journal::query()->count())->toBe(1);

    app(CurrentSchool::class)->clear();
});
