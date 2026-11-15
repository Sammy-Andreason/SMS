<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Jobs\VerifyLedgerJob;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fixtures\Modules\FixturePosting\FixtureSubledger;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * ledger:verify (design 5.1, 10.2): the books checked again from the posted rows. The tests that break the books on
 * purpose leave them unchecked by the after-each check (leaveBooksUnchecked), which would report the same findings.
 */

/**
 * The current school's findings, as "check: message".
 *
 * @return list<string>
 */
function verifyFindings(?FiscalPeriod $period = null): array
{
    return array_map(fn (Finding $finding): string => $finding->check.': '.$finding->message, app(LedgerVerifier::class)->run($period)->findings());
}

/** The school's 2027 books, with an accountant and a principal; signs the accountant in. */
function verifyBooks(): School
{
    $school = School::factory()->create(['slug' => 'verify-'.Str::lower(Str::random(8))]);
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return $school;
}

it('verify passes on an empty school', function (): void {
    ActsInSchool::as(School::factory()->create());
    expect(app(LedgerVerifier::class)->run()->passed())->toBeTrue()
        ->and(verifyFindings())->toBe([]);

    // And on books with postings, a reversal, and a month closed and reopened around them.
    $school = verifyBooks();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $student = (string) Str::uuid7();
    $charge = Postings::post(Postings::charge($student, 1_400_000));
    Postings::post(Postings::charge($student, 500_000, '2027-02-03'));
    Postings::reverse($charge);
    $january = FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail();
    Carbon::setTestNow(now()->addMinute());
    app(ClosePeriod::class)->handle($january);
    Carbon::setTestNow(now()->addMinute());
    ActsInSchool::signedIn($school, $principal);
    app(ReopenPeriod::class)->handle($january, 'A late receipt');
    Carbon::setTestNow(now()->addMinute());
    Postings::post(Postings::charge($student, 300_000, '2027-01-25'));

    $result = app(LedgerVerifier::class)->run();
    expect($result->passed())->toBeTrue()
        ->and($result->findings())->toBe([])
        ->and(verifyFindings($january))->toBe([]);
});

it('verify reports a control account that disagrees', function (): void {
    leaveBooksUnchecked('the fixture subledger disagrees with the books on purpose');
    verifyBooks();
    $student = (string) Str::uuid7();
    Postings::post(Postings::charge($student, 1_400_000));

    $subledger = FixtureSubledger::install();
    $subledger->owed[$student] = 1_400_000;
    expect(verifyFindings())->toBe([]);

    // The fixture's record says the student owes less than Fees receivable holds for them.
    $subledger->owed[$student] = 1_000_000;
    $result = app(LedgerVerifier::class)->run();
    expect($result->passed())->toBeFalse()
        ->and(verifyFindings())->toBe(["fixture.receivable_per_student: Student {$student} owes 1000000 by the fixture's record, 1400000 on Fees receivable."]);
});

it('verify reports a gap in journal numbers', function (): void {
    leaveBooksUnchecked('a journal number is given out with no journal on purpose');
    verifyBooks();
    Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
    expect(verifyFindings())->toBe([]);

    // A number of 2027 given out and kept, with no journal: the next journal is JV-2027-000003, and 000002 is missing.
    DB::transaction(fn (): int => app(Numbering::class)->next('journal', '2027'));
    $third = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));

    expect($third->journalNo)->toBe('JV-2027-000003')
        ->and(verifyFindings())->toBe(['ledger.verify.numbering_gap: Journal numbers of 2027 have a gap: 3 numbers given out, 2 journals.']);

    // With a month, its year's numbering is checked.
    $june = FiscalPeriod::query()->where('starts_on', '2027-06-01')->firstOrFail();
    expect(verifyFindings($june))->toBe(['ledger.verify.numbering_gap: Journal numbers of 2027 have a gap: 3 numbers given out, 2 journals.']);
});

it('verify reports a journal numbered apart from the counter', function (): void {
    leaveBooksUnchecked('a journal is written with a number of its own on purpose');
    verifyBooks();
    Postings::post(Postings::charge((string) Str::uuid7(), 100_000));

    $june = FiscalPeriod::query()->where('starts_on', '2027-06-01')->firstOrFail();
    $loose = Journal::factory()->forPeriod($june)->create(['journal_no' => 'JV-2027-000099']);
    foreach ([[Money::chhetrum(100), Money::zero(), '1010'], [Money::zero(), Money::chhetrum(100), '4210']] as $i => [$debit, $credit, $code]) {
        JournalLine::factory()->create(['journal_id' => $loose->id, 'line_no' => $i + 1, 'account_id' => LedgerChart::account($code)->id, 'debit_amount' => $debit, 'credit_amount' => $credit]);
    }

    expect(verifyFindings())->toBe(['ledger.verify.numbering_gap: Journal numbers of 2027 have a gap: 1 numbers given out, 2 journals.']);
});

it('verify reports a journal that does not balance, and books whose debits and credits differ', function (): void {
    leaveBooksUnchecked('the journal is left unbalanced on purpose');
    verifyBooks();
    $january = FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail();
    $february = FiscalPeriod::query()->where('starts_on', '2027-02-01')->firstOrFail();
    Postings::post(Postings::charge((string) Str::uuid7(), 100_000, '2027-02-10'));

    // The balance check is deferred to the commit, which the test's own transaction never reaches.
    $journal = DB::transaction(function () use ($january): Journal {
        $number = app(Numbering::class)->next('journal', '2027');
        $journal = Journal::factory()->forPeriod($january)->create(['journal_no' => 'JV-2027-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT), 'total_amount' => Money::chhetrum(500)]);
        JournalLine::factory()->create(['journal_id' => $journal->id, 'line_no' => 1, 'account_id' => LedgerChart::account('1010')->id, 'debit_amount' => Money::chhetrum(400), 'credit_amount' => Money::zero()]);

        return $journal;
    });

    expect(verifyFindings())->toBe([
        "ledger.verify.unbalanced: Journal {$journal->journal_no} does not balance: 1 lines, debits Nu. 4.00, credits Nu. 0.00, total Nu. 5.00.",
        'ledger.verify.totals: The books do not balance: debits Nu. 1,004.00, credits Nu. 1,000.00.',
    ])
        ->and(verifyFindings($january))->toBe([
            "ledger.verify.unbalanced: Journal {$journal->journal_no} does not balance: 1 lines, debits Nu. 4.00, credits Nu. 0.00, total Nu. 5.00.",
            'ledger.verify.totals: The books do not balance: debits Nu. 4.00, credits Nu. 0.00.',
        ])
        // February's journal balances: the month on its own checks out.
        ->and(verifyFindings($february))->toBe([]);
});

it('verify reports a journal posted while its month was closed', function (): void {
    leaveBooksUnchecked('a close event is written before a journal of the month on purpose');
    $school = verifyBooks();
    $january = FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail();
    $user = ActsInSchool::userWithRole($school, Role::Accountant);
    Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 10:00:00'));
    $journal = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));

    // A close a minute before the posting, as if the month had been closed then and the posting got through.
    $event = fn (string $at, PeriodAction $action, ?string $reason = null) => LedgerPeriodEvent::factory()->create(['fiscal_period_id' => $january->id, 'action' => $action, 'by_user_id' => $user->id, 'at' => $at, 'reason' => $reason]);
    $event('2027-03-01 09:59:00', PeriodAction::Closed);
    expect(verifyFindings())->toBe(["ledger.verify.posted_while_closed: Journal {$journal->journalNo} was posted while its month was closed."]);

    // Reopened before the posting: it went into an open month.
    $event('2027-03-01 09:59:30', PeriodAction::Reopened, 'A late receipt');
    expect(verifyFindings())->toBe([]);

    // Closed again in the very second of the posting: which came first cannot be told, so it is not reported.
    $event('2027-03-01 10:00:00', PeriodAction::Closed);
    expect(verifyFindings())->toBe([]);
});

it('verify reports a reversal that does not mirror its journal', function (): void {
    leaveBooksUnchecked('a reversal is written by hand on purpose');
    verifyBooks();
    $january = FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail();
    $original = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));

    // Balanced and numbered, but back to cash rather than receivable and income.
    $reversal = DB::transaction(function () use ($january, $original): Journal {
        $number = app(Numbering::class)->next('journal', '2027');
        $reversal = Journal::factory()->forPeriod($january)->create([
            'journal_no' => 'JV-2027-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT), 'kind' => JournalKind::Reversal,
            'reverses_journal_id' => $original->id, 'source_type' => 'tests.source', 'total_amount' => Money::chhetrum(100_000),
        ]);
        foreach ([[Money::chhetrum(100_000), Money::zero(), '1010'], [Money::zero(), Money::chhetrum(100_000), '4210']] as $i => [$debit, $credit, $code]) {
            JournalLine::factory()->create(['journal_id' => $reversal->id, 'line_no' => $i + 1, 'account_id' => LedgerChart::account($code)->id, 'debit_amount' => $debit, 'credit_amount' => $credit]);
        }

        return $reversal;
    });

    expect(verifyFindings())->toBe(["ledger.verify.bad_reversal: Journal {$reversal->journal_no} does not mirror the journal it reverses, {$original->journalNo}."]);
});

it('verify reports a line on a group or with the wrong party, which only the owner can write past the trigger', function (): void {
    leaveBooksUnchecked('runs on the owner connection, in a transaction of its own that is rolled back');
    $owner = DB::connection('pgsql_owner');
    $default = DB::getDefaultConnection();
    $owner->beginTransaction();
    DB::setDefaultConnection('pgsql_owner');
    Transactions::useTestBaseline(DB::transactionLevel());

    try {
        $school = School::factory()->create();
        booksOf($school);
        $journal = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
        $lines = JournalLine::query()->where('journal_id', $journal->id)->orderBy('line_no')->get()->all();

        // Past the lines trigger (the owner may switch it off, in this rolled-back transaction only): the income
        // line moved to the Fee income group, and the receivable line's student taken off.
        $owner->statement('alter table journal_lines disable trigger journal_lines_account');
        $owner->statement('alter table journal_lines disable trigger journal_lines_insert_only');
        $owner->update('update journal_lines set account_id = ? where id = ?', [LedgerChart::account('4000')->id, $lines[1]->id]);
        $owner->update('update journal_lines set party_kind = null, party_id = null where id = ?', [$lines[0]->id]);

        expect(verifyFindings())->toBe([
            "ledger.verify.misfit_line: Line 1 of journal {$journal->journalNo} does not fit account 1200: a group, or the wrong party.",
            "ledger.verify.misfit_line: Line 2 of journal {$journal->journalNo} does not fit account 4000: a group, or the wrong party.",
        ]);
    } finally {
        app(CurrentSchool::class)->clear();
        DB::setDefaultConnection($default);
        $owner->rollBack();
        Transactions::useTestBaseline(DB::transactionLevel());
    }
});

it('the command exits non-zero on a finding', function (): void {
    leaveBooksUnchecked('the fixture subledger disagrees with the books on purpose');
    $school = verifyBooks();
    $student = (string) Str::uuid7();
    Postings::post(Postings::charge($student, 1_400_000));
    app(CurrentSchool::class)->clear();

    expect(Artisan::call('ledger:verify', ['--school' => $school->slug]))->toBe(0)
        ->and(Artisan::output())->toContain($school->slug.': The books check out.');

    FixtureSubledger::install()->owed[$student] = 0;
    expect(Artisan::call('ledger:verify', ['--school' => $school->slug]))->toBe(1)
        ->and(Artisan::output())->toContain($school->slug.': The books have 1 problems.')
        ->toContain("[fixture.receivable_per_student] Student {$student} owes 0 by the fixture's record, 1400000 on Fees receivable.");
});

it('the nightly job writes ledger.verify.failed to the audit log when the books are wrong, and nothing when right', function (): void {
    leaveBooksUnchecked('the fixture subledger disagrees with the books on purpose');
    $school = verifyBooks();
    $student = (string) Str::uuid7();
    Postings::post(Postings::charge($student, 1_400_000));

    VerifyLedgerJob::dispatchSync();
    expect(inSchool($school, fn (): int => AuditEvent::query()->where('action', VerifyLedgerJob::FAILED)->count()))->toBe(0);

    FixtureSubledger::install()->owed[$student] = 0;
    VerifyLedgerJob::dispatchSync();
    $event = inSchool($school, fn (): AuditEvent => AuditEvent::query()->where('action', VerifyLedgerJob::FAILED)->sole());
    expect($event->after)->toBe(['findings' => [[
        'check' => FixtureSubledger::CHECK,
        'message' => "Student {$student} owes 0 by the fixture's record, 1400000 on Fees receivable.",
    ]]]);
});

it('schedules VerifyLedgerJob nightly for each school with the ledger on', function (): void {
    [$on, $off] = twoSchools();
    inSchool($on, fn () => SchoolModule::factory()->create(['module_key' => 'ledger', 'enabled_at' => now()]));
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === VerifyLedgerJob::SCHEDULE);

    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('0 20 * * *');

    $event?->run(app());

    $schools = Queue::pushed(VerifyLedgerJob::class)->map(fn (mixed $job): string => $job instanceof VerifyLedgerJob ? $job->schoolId : '')->all();
    expect($schools)->toBe([$on->id]);
});
