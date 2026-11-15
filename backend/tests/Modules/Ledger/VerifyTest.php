<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Jobs\VerifyLedgerJob;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\Queries\VerifyQueries;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Audit\AuditVia;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fixtures\Modules\FixturePosting\FixtureSubledger;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Postings;

/*
 * ledger:verify (design 5.1, 10.2): the books checked again from the posted rows. A test that breaks the books on
 * purpose leaves them unchecked by the after-each check (ChecksBooksAfterEach::leaveUnchecked), which would report
 * the same findings. Every clause of every check has a test that trips it.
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

/** The school's 2027 books, with an accountant signed in. */
function verifyBooks(): School
{
    $school = School::factory()->create(['slug' => 'verify-'.Str::lower(Str::random(8))]);
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return $school;
}

function monthOf(string $startsOn): FiscalPeriod
{
    return FiscalPeriod::query()->where('starts_on', $startsOn)->firstOrFail();
}

/**
 * A reversal of $original in $month written round the Poster, with $lines as Postings::handWritten takes them.
 *
 * @param  list<array{0: string, 1: int, 2: int, 3?: string}>  $lines
 * @param  array<string, mixed>  $attributes
 */
function handReversal(FiscalPeriod $month, string $original, array $lines, array $attributes = []): Journal
{
    return Postings::handWritten($month, $lines, ['kind' => JournalKind::Reversal, 'reverses_journal_id' => $original, 'source_type' => 'tests.source', ...$attributes]);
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
    $january = monthOf('2027-01-01');
    app(ClosePeriod::class)->handle($january);
    ActsInSchool::signedIn($school, $principal);
    app(ReopenPeriod::class)->handle($january, 'A late receipt');
    Postings::post(Postings::charge($student, 300_000, '2027-01-25'));

    $result = app(LedgerVerifier::class)->run();
    expect($result->passed())->toBeTrue()
        ->and($result->findings())->toBe([])
        ->and(verifyFindings($january))->toBe([]);
});

it('verify reports a control account that disagrees', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the fixture subledger disagrees with the books on purpose');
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

    // A student the fixture's record does not know of, with a balance on Fees receivable, is found too.
    $subledger->owed[$student] = 1_400_000;
    $stranger = (string) Str::uuid7();
    Postings::post(Postings::charge($stranger, 300_000));
    expect(verifyFindings())->toBe(["fixture.receivable_per_student: Student {$stranger} owes 0 by the fixture's record, 300000 on Fees receivable."]);
});

it('verify reports a gap in journal numbers', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('a journal number is given out with no journal on purpose');
    verifyBooks();
    Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
    expect(verifyFindings())->toBe([]);

    // A number of 2027 given out and kept, with no journal: the next journal is JV-2027-000003, and 000002 is missing.
    DB::transaction(fn (): int => app(Numbering::class)->next('journal', '2027'));
    $third = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));

    $gap = 'ledger.verify.numbering_gap: Journal numbers of 2027 have a gap: 3 numbers given out, 2 journals numbered 1 to 3.';
    expect($third->journalNo)->toBe('JV-2027-000003')
        ->and(verifyFindings())->toBe([$gap])
        // With a month, its year's numbering is checked.
        ->and(verifyFindings(monthOf('2027-06-01')))->toBe([$gap]);
});

it('verify reports a journal numbered apart from the counter, alone or filling a burnt number\'s count', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('journals are written with numbers of their own on purpose');
    verifyBooks();
    Postings::post(Postings::charge((string) Str::uuid7(), 100_000));

    // Off the counter: one number given out, two journals.
    $loose = Postings::handWritten(monthOf('2027-06-01'), [['1010', 100, 0], ['4210', 0, 100]], numbered: false);
    expect(verifyFindings())->toBe(["ledger.verify.numbering_gap: Journal numbers of 2027 have a gap: 1 numbers given out, 2 journals numbered 1 to {$loose->journal_seq}."]);

    // A burnt number as well: as many journals as numbers given out, but not numbered 1 to 3.
    DB::transaction(fn (): int => app(Numbering::class)->next('journal', '2027'));
    Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
    expect(verifyFindings())->toBe(["ledger.verify.numbering_gap: Journal numbers of 2027 have a gap: 3 numbers given out, 3 journals numbered 1 to {$loose->journal_seq}."]);
});

it('refuses a journal number below one, or one repeated in its year', function (): void {
    verifyBooks();

    // Neither can be stored, so the verifier's clauses for them (lowest 1, numbers distinct) are a second line.
    expectViolation(fn () => Postings::handWritten(monthOf('2027-01-01'), [['1010', 100, 0], ['4210', 0, 100]], ['journal_seq' => 0], numbered: false), 'journals_journal_seq_positive');
    $first = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
    expectViolation(fn () => Postings::handWritten(monthOf('2027-01-01'), [['1010', 100, 0], ['4210', 0, 100]], ['journal_seq' => 1], numbered: false), 'journals_school_id_fiscal_year_id_journal_seq_unique');
    expect($first->journalNo)->toBe('JV-2027-000001');
});

it('verify reports a journal that does not balance, by each of its rules, and books whose debits and credits differ', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('journals are left unbalanced on purpose');
    verifyBooks();
    $january = monthOf('2027-01-01');
    $february = monthOf('2027-02-01');
    Postings::post(Postings::charge((string) Str::uuid7(), 100_000, '2027-02-10'));

    // Debits and credits differ (the debits are the total).
    $uneven = Postings::handWritten($january, [['1010', 400, 0], ['4210', 0, 300]]);
    // Balanced, but not adding up to the journal's total.
    $short = Postings::handWritten($january, [['1010', 100, 0], ['4210', 0, 100]], ['total_amount' => Money::chhetrum(500)]);
    // No lines at all (fewer than two; and short of its total).
    $empty = Postings::handWritten($january, [], ['total_amount' => Money::chhetrum(100)]);

    $journals = [
        "ledger.verify.unbalanced: Journal {$uneven->journal_no} does not balance: 2 lines, debits Nu. 4.00, credits Nu. 3.00, total Nu. 4.00.",
        "ledger.verify.unbalanced: Journal {$short->journal_no} does not balance: 2 lines, debits Nu. 1.00, credits Nu. 1.00, total Nu. 5.00.",
        "ledger.verify.unbalanced: Journal {$empty->journal_no} does not balance: 0 lines, debits Nu. 0.00, credits Nu. 0.00, total Nu. 1.00.",
    ];
    expect(verifyFindings())->toBe([...$journals, 'ledger.verify.totals: The books do not balance: debits Nu. 1,005.00, credits Nu. 1,004.00.'])
        ->and(verifyFindings($january))->toBe([...$journals, 'ledger.verify.totals: The books do not balance: debits Nu. 5.00, credits Nu. 4.00.'])
        // February's journal balances: the month on its own checks out.
        ->and(verifyFindings($february))->toBe([]);
});

it('verify reports a journal posted while its month was closed', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('close events are written round the close, before a journal of the month, on purpose');
    $school = verifyBooks();
    $january = monthOf('2027-01-01');
    $user = ActsInSchool::userWithRole($school, Role::Accountant);
    Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 10:00:00.500000'));
    $journal = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
    $event = fn (string $at, PeriodAction $action) => LedgerPeriodEvent::factory()->create(['fiscal_period_id' => $january->id, 'action' => $action, 'by_user_id' => $user->id, 'at' => CarbonImmutable::parse($at), 'reason' => $action === PeriodAction::Reopened ? 'A late receipt' : null]);
    $closed = ["ledger.verify.posted_while_closed: Journal {$journal->journalNo} was posted while its month was closed."];

    // A close in the same second, a microsecond before the posting: the month was closed when it was posted.
    $event('2027-03-01 10:00:00.499999', PeriodAction::Closed);
    expect(verifyFindings())->toBe($closed);

    // Reopened at the very instant of the posting: a posting that went through found its month open.
    $event('2027-03-01 10:00:00.500000', PeriodAction::Reopened);
    expect(verifyFindings())->toBe([]);

    // Closed again at that instant: the close waited for the posting, so it came after.
    $event('2027-03-01 10:00:00.500000', PeriodAction::Closed);
    expect(verifyFindings())->toBe([]);
});

it('verify reports a journal dated before the switch-over date, or with no switch-over date at all', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the switch-over date is moved past a posted journal on purpose');
    verifyBooks();
    $journal = Postings::post(Postings::charge((string) Str::uuid7(), 100_000, '2027-01-15'));
    expect(verifyFindings())->toBe([]);

    // The Poster refuses such a date; this finds one that got past it (the date moved, or a journal written round it).
    LedgerChart::switchOverOn('2027-02-01');
    expect(verifyFindings())->toBe(["ledger.verify.before_switch_over: Journal {$journal->journalNo} is dated 15 January 2027, before the switch-over date (1 February 2027)."])
        ->and(verifyFindings(monthOf('2027-02-01')))->toBe([])
        ->and(verifyFindings(monthOf('2027-01-01')))->toHaveCount(1);
    // The day itself is in.
    LedgerChart::switchOverOn('2027-01-15');
    expect(verifyFindings())->toBe([]);

    LedgerChart::switchOverOn(null);
    expect(verifyFindings())->toBe(["ledger.verify.before_switch_over: Journal {$journal->journalNo} is dated 15 January 2027, and the books have no switch-over date: Books setup is not complete."]);
});

it('verify orders events of one earlier instant by id, reopen-first only at the posting\'s own instant', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('close events are written round the close, before a journal of the month, on purpose');
    $school = verifyBooks();
    $january = monthOf('2027-01-01');
    $user = ActsInSchool::userWithRole($school, Role::Accountant);
    Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 10:00:00.500000'));
    $journal = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
    $event = fn (string $at, PeriodAction $action) => LedgerPeriodEvent::factory()->create(['fiscal_period_id' => $january->id, 'action' => $action, 'by_user_id' => $user->id, 'at' => CarbonImmutable::parse($at), 'reason' => $action === PeriodAction::Reopened ? 'A late receipt' : null]);

    // Reopened and then closed again at one instant before the posting: the close is the later (by id), so the
    // month was closed when the journal was posted.
    $event('2027-03-01 10:00:00.400000', PeriodAction::Reopened);
    $event('2027-03-01 10:00:00.400000', PeriodAction::Closed);
    expect(verifyFindings())->toBe(["ledger.verify.posted_while_closed: Journal {$journal->journalNo} was posted while its month was closed."]);
});

it('keeps the created and updated times of journals and period events to the microsecond too', function (): void {
    verifyBooks();
    Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 10:00:00.987654'));
    $journal = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
    app(ClosePeriod::class)->handle(monthOf('2027-02-01'));

    $times = fn (string $table): array => dbRows("select to_char(created_at at time zone 'UTC', 'HH24:MI:SS.US') as created, to_char(updated_at at time zone 'UTC', 'HH24:MI:SS.US') as updated from {$table}");
    $kept = [['created' => '10:00:00.987654', 'updated' => '10:00:00.987654']];
    // As posted_at and at are: a timestamp sent with microseconds is kept, not rounded to the second.
    expect($times('journals'))->toBe($kept)
        ->and($times('ledger_period_events'))->toBe($kept)
        ->and($journal->id)->not->toBe('');
});

it('keeps posting and close times to the microsecond', function (): void {
    verifyBooks();
    Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 10:00:00.123456'));
    $journal = Postings::post(Postings::charge((string) Str::uuid7(), 100_000));
    app(ClosePeriod::class)->handle(monthOf('2027-02-01'));

    expect(Journal::query()->findOrFail($journal->id)->posted_at->format('H:i:s.u'))->toBe('10:00:00.123456')
        ->and(LedgerPeriodEvent::query()->sole()->at->format('H:i:s.u'))->toBe('10:00:00.123456');
});

it('verify reports a reversal that does not mirror its journal, by each of its rules', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('reversals are written by hand on purpose');
    verifyBooks();
    $january = monthOf('2027-01-01');
    $student = (string) Str::uuid7();

    // The originals first, through the Poster (whose balance check would also check the unbalanced ones below).
    $original = Postings::post(Postings::charge($student, 100_000));
    $split = Postings::post(Postings::request([
        Postings::line('fees.receivable', Side::Debit, 100, $student),
        Postings::line('4010', Side::Credit, 60),
        Postings::line('4020', Side::Credit, 40),
    ]));
    $other = Postings::post(Postings::charge($student, 200));
    $reversed = Postings::post(Postings::charge($student, 500));
    $reversal = Postings::reverse($reversed);

    // Balanced, but back to cash rather than receivable and income.
    $wrong = handReversal($january, $original->id, [['1010', 100_000, 0], ['4210', 0, 100_000]]);
    expect(verifyFindings())->toBe(["ledger.verify.bad_reversal: Journal {$wrong->journal_no} does not mirror the journal it reverses, {$original->journalNo}."]);
    // A line of the original left out (found from the original's side): it does not balance either.
    $short = handReversal($january, $split->id, [['1200', 0, 100, $student], ['4010', 60, 0]], ['total_amount' => Money::chhetrum(100)]);
    // The lines mirrored, but another total: it does not balance either.
    $total = handReversal($january, $other->id, [['1200', 0, 200, $student], ['4010', 200, 0]], ['total_amount' => Money::chhetrum(300)]);
    // A mirror of a reversal: a reversal reversed.
    $again = handReversal($january, $reversal->id, [['1200', 500, 0, $student], ['4010', 0, 500]]);

    $findings = array_values(array_filter(verifyFindings(), fn (string $line): bool => str_starts_with($line, 'ledger.verify.bad_reversal')));
    expect($findings)->toBe([
        "ledger.verify.bad_reversal: Journal {$wrong->journal_no} does not mirror the journal it reverses, {$original->journalNo}.",
        "ledger.verify.bad_reversal: Journal {$short->journal_no} does not mirror the journal it reverses, {$split->journalNo}.",
        "ledger.verify.bad_reversal: Journal {$total->journal_no} does not mirror the journal it reverses, {$other->journalNo}.",
        "ledger.verify.bad_reversal: Journal {$again->journal_no} does not mirror the journal it reverses, {$reversal->journalNo}.",
    ]);
});

it('verify reports a reversal with a line the original does not have, found from the reversal\'s side alone', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('reversals are written by hand on purpose');
    verifyBooks();
    $january = monthOf('2027-01-01');
    $student = (string) Str::uuid7();
    $original = Postings::post(Postings::charge($student, 100_000));

    // Every line of the original mirrored, the same total, and an extra balanced pair: nothing of the original is
    // missing from the reversal, so only the reversal's own side of the comparison finds it.
    $extra = handReversal($january, $original->id, [['1200', 0, 100_000, $student], ['4010', 100_000, 0], ['1010', 50, 0], ['4210', 0, 50]], ['total_amount' => Money::chhetrum(100_000)]);

    $findings = array_values(array_filter(verifyFindings(), fn (string $line): bool => str_starts_with($line, 'ledger.verify.bad_reversal')));
    expect($findings)->toBe(["ledger.verify.bad_reversal: Journal {$extra->journal_no} does not mirror the journal it reverses, {$original->journalNo}."]);
});

it('treats a row that is not an object, or text where a number belongs, as a driver surprise', function (): void {
    $rows = new ReflectionMethod(VerifyQueries::class, 'rows');

    expect(fn () => $rows->invoke(null, 'select 1.5::numeric as debit', null, ['debit']))->toThrow(LogicException::class, 'debit')
        ->and(fn () => $rows->invoke(null, 'select 7 as journal', null, []))->toThrow(LogicException::class, 'journal')
        ->and($rows->invoke(null, "select 'JV-1' as journal, 3 as lines", null, ['lines']))->toBe([['journal' => 'JV-1', 'lines' => 3]]);
});

it('verify reports a line on a group, an archived account, or with the wrong party, which only the owner can write past the triggers', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('runs on the owner connection, in a transaction of its own that is rolled back');

    asOwnerPastTriggers([['journal_lines', 'journal_lines_account'], ['journal_lines', 'journal_lines_insert_only'], ['ledger_accounts', 'ledger_accounts_posted']], function (Closure $disableTriggers): void {
        $school = School::factory()->create();
        booksOf($school);
        $student = (string) Str::uuid7();
        $charge = Postings::post(Postings::charge($student, 100_000));
        $payment = Postings::post(Postings::request([
            Postings::line('1010', Side::Debit, 100),
            Postings::line('fees.receivable', Side::Credit, 100, $student),
        ]));
        $tuition = Postings::post(Postings::charge($student, 300));
        $cash = Postings::post(Postings::request([
            Postings::line('1100', Side::Debit, 50),
            Postings::line('4210', Side::Credit, 50),
        ]));
        $lines = fn (string $journalId): array => JournalLine::query()->where('journal_id', $journalId)->orderBy('line_no')->get()->all();
        expect(verifyFindings())->toBe([]);

        $disableTriggers();
        $owner = DB::connection('pgsql_owner');
        // On the Fee income group.
        $owner->update('update journal_lines set account_id = ? where id = ?', [LedgerChart::account('4000')->id, $lines($charge->id)[1]->id]);
        // On a receivable line with no student.
        $owner->update('update journal_lines set party_kind = null, party_id = null where id = ?', [$lines($charge->id)[0]->id]);
        // A student on cash, which takes no party.
        $owner->update('update journal_lines set party_kind = ?, party_id = ? where id = ?', [PartyKind::Student->value, $student, $lines($payment->id)[0]->id]);
        // A supplier on Fees receivable, which takes a student.
        $owner->update('update journal_lines set party_kind = ? where id = ?', [PartyKind::Supplier->value, $lines($tuition->id)[0]->id]);
        // On an account archived since.
        $owner->update('update ledger_accounts set archived_at = now() where id = ?', [LedgerChart::account('4210')->id]);

        expect(verifyFindings())->toBe([
            "ledger.verify.misfit_line: Line 1 of journal {$charge->journalNo} does not fit account 1200: a group, archived, or the wrong party.",
            "ledger.verify.misfit_line: Line 2 of journal {$charge->journalNo} does not fit account 4000: a group, archived, or the wrong party.",
            "ledger.verify.misfit_line: Line 1 of journal {$payment->journalNo} does not fit account 1010: a group, archived, or the wrong party.",
            "ledger.verify.misfit_line: Line 1 of journal {$tuition->journalNo} does not fit account 1200: a group, archived, or the wrong party.",
            "ledger.verify.misfit_line: Line 2 of journal {$cash->journalNo} does not fit account 4210: a group, archived, or the wrong party.",
        ]);
    });
});

it('verify reports a line on accumulated surplus outside an opening journal or the reversal of one, which only the owner can write', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('runs on the owner connection, in a transaction of its own that is rolled back');

    asOwnerPastTriggers([['journal_lines', 'journal_lines_account']], function (Closure $disableTriggers): void {
        $school = School::factory()->create();
        booksOf($school);
        $january = monthOf('2027-01-01');
        $opening = Postings::post(Postings::request([Postings::line('3900', Side::Debit, 100), Postings::line('3100', Side::Credit, 100)], '2027-01-01', kind: PostingKind::Opening));
        $reversed = Postings::reverse($opening);
        expect(verifyFindings())->toBe([]);

        $disableTriggers();
        $normal = Postings::handWritten($january, [['3900', 100, 0], ['3100', 0, 100]]);
        $manual = Postings::handWritten($january, [['3100', 100, 0], ['3900', 0, 100]], ['kind' => JournalKind::Manual]);
        $plain = Postings::post(Postings::charge((string) Str::uuid7(), 100));
        $badReversal = handReversal($january, $plain->id, [['4010', 100, 0], ['3100', 0, 100]]);

        expect(array_values(array_filter(verifyFindings(), fn (string $line): bool => str_starts_with($line, 'ledger.verify.surplus'))))->toBe([
            "ledger.verify.surplus_outside_opening: Line 2 of journal {$normal->journal_no} posts accumulated surplus outside the opening balances.",
            "ledger.verify.surplus_outside_opening: Line 1 of journal {$manual->journal_no} posts accumulated surplus outside the opening balances.",
            "ledger.verify.surplus_outside_opening: Line 2 of journal {$badReversal->journal_no} posts accumulated surplus outside the opening balances.",
        ])->and($reversed->journalNo)->not->toBe('');
    });
});

it('verify reports a journal dated outside its month, or of a month of another year, which only the owner can write', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('runs on the owner connection, in a transaction of its own that is rolled back');

    asOwnerPastTriggers([['journals', 'journals_period']], function (Closure $disableTriggers): void {
        booksOf(School::factory()->create());
        $january = monthOf('2027-01-01');
        app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2028-01-01'));
        $nextYear = FiscalYear::query()->where('name', '2028')->sole();
        Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-31'));
        expect(verifyFindings())->toBe([]);

        $disableTriggers();
        $outside = Postings::handWritten($january, [['1010', 100, 0], ['4090', 0, 100]], ['entry_date' => '2027-02-01']);
        $before = Postings::handWritten($january, [['1010', 100, 0], ['4090', 0, 100]], ['entry_date' => '2026-12-31']);
        $otherYear = Postings::handWritten($january, [['1010', 100, 0], ['4090', 0, 100]], ['fiscal_year_id' => $nextYear->id], numbered: false);

        expect(array_values(array_filter(verifyFindings(), fn (string $line): bool => str_starts_with($line, 'ledger.verify.misdated'))))->toEqualCanonicalizing([
            "ledger.verify.misdated: Journal {$outside->journal_no} is dated 1 February 2027, outside its month (January 2027) or of a month of another year.",
            "ledger.verify.misdated: Journal {$before->journal_no} is dated 31 December 2026, outside its month (January 2027) or of a month of another year.",
            "ledger.verify.misdated: Journal {$otherYear->journal_no} is dated 1 January 2027, outside its month (January 2027) or of a month of another year.",
        ])->and(array_filter(verifyFindings(monthOf('2027-02-01')), fn (string $line): bool => str_starts_with($line, 'ledger.verify.misdated')))->toBe([]);
    });
});

it('the command exits non-zero on a finding', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the fixture subledger disagrees with the books on purpose');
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

it('the nightly job writes ledger.verify.failed to the audit log when the books are wrong, and ledger.verify.passed when right', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the fixture subledger disagrees with the books on purpose');
    $school = verifyBooks();
    $student = (string) Str::uuid7();
    Postings::post(Postings::charge($student, 1_400_000));

    // A passing run leaves its time where the accountant's "last verified" (L2) can read it: the audit log.
    Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 20:00:00'));
    VerifyLedgerJob::dispatchSync();
    $passed = inSchool($school, fn (): AuditEvent => AuditEvent::query()->where('action', VerifyLedgerJob::PASSED)->sole());
    expect(inSchool($school, fn (): int => AuditEvent::query()->where('action', VerifyLedgerJob::FAILED)->count()))->toBe(0)
        ->and($passed->occurred_at->toDateTimeString())->toBe('2027-03-01 20:00:00')
        ->and($passed->after)->toBe(['journals' => 1]);
    Carbon::setTestNow();

    FixtureSubledger::install()->owed[$student] = 0;
    VerifyLedgerJob::dispatchSync();
    $event = inSchool($school, fn (): AuditEvent => AuditEvent::query()->where('action', VerifyLedgerJob::FAILED)->sole());
    expect($event->after)->toBe(['findings' => [[
        'check' => FixtureSubledger::CHECK,
        'message' => "Student {$student} owes 0 by the fixture's record, 1400000 on Fees receivable.",
    ]]]);
});

it('the nightly job writes ledger.verify.failed from a worker with nobody signed in', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the fixture subledger disagrees with the books on purpose');
    config(['queue.default' => 'database']);
    $school = verifyBooks();
    $student = (string) Str::uuid7();
    Postings::post(Postings::charge($student, 1_400_000));
    FixtureSubledger::install()->owed[$student] = 0;

    // Queued as the schedule queues it, then run by a worker: no user, no request, no school until the job's own.
    VerifyLedgerJob::dispatch();
    Auth::guard('web')->forgetUser();
    app()->forgetInstance(AccessContext::class);
    app(CurrentSchool::class)->clear();
    expect(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true, '--tries' => 1]))->toBe(0);

    $event = inSchool($school, fn (): AuditEvent => AuditEvent::query()->where('action', VerifyLedgerJob::FAILED)->sole());
    expect([$event->actor_user_id, $event->via])->toBe([null, AuditVia::Job])
        ->and($event->after)->toBe(['findings' => [['check' => FixtureSubledger::CHECK, 'message' => "Student {$student} owes 0 by the fixture's record, 1400000 on Fees receivable."]]]);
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
