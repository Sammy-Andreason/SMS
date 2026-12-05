<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\RestoreAccount;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * A posting and an archive of the same account, on two real connections outside the test's wrapping transaction.
 * The lines trigger holds the account FOR SHARE until the posting commits, and ArchiveAccount holds it FOR UPDATE
 * before it looks for lines, so whichever starts first, the other waits and then sees what it did.
 */

/**
 * The race school's January 2027 and two postable accounts (no chart: nothing to unpick but these).
 *
 * @return array{FiscalPeriod, LedgerAccount, LedgerAccount}
 */
function racedBooks(School $school): array
{
    ActsInSchool::as($school);
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));

    return [
        FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail(),
        LedgerAccount::factory()->create(),
        LedgerAccount::factory()->create(),
    ];
}

/**
 * An accountant signed in, as FeeHeadsTest's (the chart Actions check ledger.setup.manage themselves, phase L review
 * I7), with no staff row to purge; purgeRacedBooks() deletes the user again.
 */
function racedAccountant(): void
{
    $user = User::factory()->create();
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Accountant], null, [], null, app(PermissionRegistry::class)));
}

/** Removes what a race committed: its facts and books by the owner's purge, its audit, then the school (and any racedAccountant()). */
function purgeRacedBooks(?School $school): void
{
    $userId = Auth::id();
    app()->forgetInstance(AccessContext::class);
    RaceConnection::close(null, fn () => null);

    if ($school instanceof School) {
        ActsInSchool::purgeAudit($school);
        ActsInSchool::purgeFacts($school, ['journal_lines', 'journals', 'fiscal_periods', 'fiscal_years', 'ledger_accounts']);
    }
    if (is_string($userId)) {
        DB::connection('pgsql_owner')->table('users')->where('id', $userId)->delete();
    }
}

/** The holder's posting: a balanced journal of Nu. 1 on the debit and credit accounts, written and held open. */
function postingHolder(): string
{
    return <<<'PHP'
            $pdo->prepare("insert into journals (id, school_id, journal_no, journal_seq, entry_date, fiscal_year_id, fiscal_period_id, kind, description, source_type, source_id, source_event, total_amount, posted_at, payload_hash, created_at, updated_at) values (?, ?, 'JV-RACE-1', 999999, '2027-01-15', ?, ?, 'normal', 'Race', 'tests.race', ?, 'recorded', 100, now(), 'hash', now(), now())")
                ->execute([$c['journal'], $c['school'], $c['year'], $c['period'], $c['source']]);
            $line = $pdo->prepare('insert into journal_lines (id, school_id, journal_id, line_no, account_id, debit_amount, credit_amount, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, now(), now())');
            $line->execute([$c['first'], $c['school'], $c['journal'], 1, $c['debit'], 100, 0]);
            $line->execute([$c['second'], $c['school'], $c['journal'], 2, $c['credit'], 0, 100]);
            echo 'posting';
        PHP;
}

it('makes a posting wait for an archive in progress, then refuses its line', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        [$january, $debit] = racedBooks($school);

        $holder = RaceHolder::start('ledger_archive_race_holder', <<<'PHP'
            $pdo->prepare('update ledger_accounts set archived_at = now() where id = ?')->execute([$c['account']]);
            echo 'archiving';
            PHP, ['school' => $school->id, 'account' => $debit->id]);

        $started = microtime(true);
        expectViolation(function () use ($january, $debit): void {
            $journal = Journal::factory()->forPeriod($january)->create();
            JournalLine::factory()->create(['journal_id' => $journal->id, 'line_no' => 1, 'account_id' => $debit->id]);
        }, 'journal_lines_account_archived');
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('archiving')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(Journal::query()->count())->toBe(0);
    } finally {
        $holder?->close();
        purgeRacedBooks($school);
    }
});

it('makes an archive wait for a posting in progress, then refuses the account', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        [$january, $debit, $credit] = racedBooks($school);
        racedAccountant();

        $holder = RaceHolder::start('ledger_posting_race_holder', postingHolder(), [
            'school' => $school->id, 'year' => $january->fiscal_year_id, 'period' => $january->id,
            'debit' => $debit->id, 'credit' => $credit->id, 'journal' => (string) Str::uuid7(),
            'source' => (string) Str::uuid7(), 'first' => (string) Str::uuid7(), 'second' => (string) Str::uuid7(),
        ]);

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(ArchiveAccount::class)->handle($debit));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('posting')
            ->and($refusal)->toBe('account|ledger.account.in_use')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($debit->fresh()?->archived_at)->toBeNull()
            ->and(JournalLine::query()->count())->toBe(2);
    } finally {
        $holder?->close();
        purgeRacedBooks($school);
    }
});

it('makes a change of a posted account wait for a posting in progress, then refuses it', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        [$january, $debit, $credit] = racedBooks($school);

        $holder = RaceHolder::start('ledger_posted_race_holder', postingHolder(), [
            'school' => $school->id, 'year' => $january->fiscal_year_id, 'period' => $january->id,
            'debit' => $debit->id, 'credit' => $credit->id, 'journal' => (string) Str::uuid7(),
            'source' => (string) Str::uuid7(), 'first' => (string) Str::uuid7(), 'second' => (string) Str::uuid7(),
        ]);

        // A raw write, round every Action: the guard waits on the lines trigger's share lock, then sees the lines.
        $started = microtime(true);
        expectViolation(fn () => DB::update('update ledger_accounts set is_postable = false where id = ?', [$debit->id]), 'ledger_accounts_posted');
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('posting')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($debit->fresh()?->is_postable)->toBeTrue();
    } finally {
        $holder?->close();
        purgeRacedBooks($school);
    }
});

it('makes a restore wait for an archive of its group in progress, then refuses it', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        racedBooks($school);
        racedAccountant();
        $group = LedgerAccount::factory()->create(['is_postable' => false]);
        $account = LedgerAccount::factory()->create(['parent_id' => $group->id, 'archived_at' => now()]);

        // The other side archives the group (as ArchiveAccount does, having found no live account under it) and
        // holds its transaction open; this side's restore reads the group FOR SHARE, waits, and sees it archived.
        $holder = RaceHolder::start('ledger_group_archive_race_holder', <<<'PHP'
            $pdo->prepare('update ledger_accounts set archived_at = now() where id = ?')->execute([$c['group']]);
            echo 'archiving';
            PHP, ['school' => $school->id, 'group' => $group->id]);

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(RestoreAccount::class)->handle($account));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('archiving')
            ->and($refusal)->toBe('account|ledger.account.parent_archived')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($account->fresh()?->archived_at)->not->toBeNull();
    } finally {
        $holder?->close();
        purgeRacedBooks($school);
    }
});
