<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\ChargeCancelled;
use App\Modules\Fees\Posting\OpeningArrears;
use App\Modules\Fees\Posting\OpeningCredit;
use App\Modules\Ledger\Actions\ApproveJournalDraft;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Calculation\OpeningCheck;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningEntry;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\ManualJournals;
use Tests\Support\Postings;

/*
 * Opening figures, the opening journal and the opening check (design 3.16, 4.4 P19; D46; plan L4, M11). The
 * accountant types the old books' closing trial balance, every account; the opening journal posts the lines of every
 * account that is not a control account, dated the switch-over date, balancing to Opening balance equity (3900). The
 * control accounts come in through their own modules' opening documents and are compared, not posted. 3900 reads
 * nothing exactly when the typed figures balance and every control account agrees.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-02-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with its 2027 books (switched over on 1 January) and its accountant signed in; and January.
 *
 * @return array{School, User, FiscalPeriod}
 */
function openingBooks(): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    [$january] = booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return [$school, $accountant, $january];
}

/**
 * Saves the figures [code => [side, ngultrum]].
 *
 * @param  array<int|string, array{Side, int}>  $figures
 */
function openingFigures(array $figures): void
{
    $typed = [];
    foreach ($figures as $code => [$side, $ngultrum]) {
        $typed[] = ['account_id' => LedgerChart::account((string) $code)->id, 'side' => $side, 'amount' => Money::ngultrum($ngultrum)];
    }
    app(SaveOpeningFigures::class)->handle($typed);
}

/**
 * The lines of $journalId as [code, debit, credit], in line order.
 *
 * @return list<array{string, string, string}>
 */
function openingJournalLines(string $journalId): array
{
    return array_values(JournalLine::query()->where('journal_id', $journalId)->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [LedgerAccount::query()->whereKey($line->account_id)->sole()->code, $line->debit_amount->formatShort(), $line->credit_amount->formatShort()])->all());
}

/**
 * The check as [code => difference], only the rows that differ, and what is left on opening equity.
 *
 * @return array{array<string, string>, string}
 */
function openingCheck(): array
{
    $differs = [];
    foreach (openingRows() as $row) {
        if (! $row['difference']->isZero()) {
            $differs[LedgerAccount::query()->whereKey($row['account_id'])->sole()->code] = $row['difference']->formatShort();
        }
    }

    return [$differs, OpeningCheck::left(OpeningReads::openingEquity())->formatShort()];
}

/**
 * The check's rows as the screen reads them.
 *
 * @return list<array{account_id: string, typed: Money, system: Money, difference: Money, is_control: bool}>
 */
function openingRows(): array
{
    $system = OpeningReads::system();

    return OpeningCheck::rows(OpeningReads::typed(OpeningReads::figures(), $system)['typed'], $system);
}

/** Whether the opening is settled: every account agrees and nothing is left on opening equity (review I-1). */
function openingSettled(): bool
{
    return OpeningCheck::settled(openingRows(), OpeningReads::openingEquity());
}

it('the opening journal excludes control accounts', function (): void {
    openingBooks();
    openingFigures(['1100' => [Side::Debit, 100_000], '1200' => [Side::Debit, 50_000], '2000' => [Side::Credit, 20_000], '3100' => [Side::Credit, 130_000]]);

    $ref = app(PostOpeningJournal::class)->handle();
    $journal = Journal::query()->findOrFail($ref->id);
    $entry = OpeningEntry::query()->sole();

    expect($journal->kind)->toBe(JournalKind::Opening)
        ->and($journal->entry_date->toDateString())->toBe('2027-01-01')
        ->and([$journal->source_type, $journal->source_id, $journal->source_event])->toBe([OpeningEntry::SOURCE_TYPE, $entry->id, OpeningEntry::EVENT])
        ->and($ref->journalNo)->toBe('JV-2027-000001')
        // Receivable (1200) and payable (2000) are left to Fees and Payables; 3900 takes their difference.
        ->and(openingJournalLines($ref->id))->toBe([['1100', '100,000', '0'], ['3100', '0', '130,000'], ['3900', '30,000', '0']])
        ->and(dbStrings('select action from audit_events where subject_id = ? order by occurred_at, id', [$entry->id]))->toBe(['ledger.journal.posted']);
});

it('the opening journal balances to opening balance equity', function (): void {
    openingBooks();

    // Nothing typed, or only control accounts: nothing to post.
    expect(refusedWith(fn () => app(PostOpeningJournal::class)->handle()))->toBe('form|ledger.opening.no_figures');
    openingFigures(['1200' => [Side::Debit, 5_000]]);
    expect(refusedWith(fn () => app(PostOpeningJournal::class)->handle()))->toBe('form|ledger.opening.no_figures');

    // Figures that do not balance: 3900 takes the difference, on the side that balances the journal.
    openingFigures(['1100' => [Side::Debit, 100_000], '1510' => [Side::Debit, 20_000], '2500' => [Side::Credit, 30_000]]);
    expect(OpeningFigure::query()->count())->toBe(3);
    $ref = app(PostOpeningJournal::class)->handle();
    expect(openingJournalLines($ref->id))->toBe([['1100', '100,000', '0'], ['1510', '20,000', '0'], ['2500', '0', '30,000'], ['3900', '0', '90,000']]);

    // Figures on ordinary accounts that balance need no line on 3900.
    app(ReverseJournal::class)->handle($ref->id, 'Typed wrong');
    openingFigures(['1100' => [Side::Debit, 100_000], '1510' => [Side::Debit, 20_000], '3100' => [Side::Credit, 120_000]]);
    expect(openingJournalLines(app(PostOpeningJournal::class)->handle()->id))->toBe([['1100', '100,000', '0'], ['1510', '20,000', '0'], ['3100', '0', '120,000']]);
});

it('takes figures for postable live accounts only, once each, and replaces them', function (): void {
    [$school] = openingBooks();
    $bank = LedgerChart::account('1100')->id;
    $figure = fn (string $accountId, int $ngultrum = 1): array => ['account_id' => $accountId, 'side' => Side::Debit, 'amount' => Money::ngultrum($ngultrum)];

    expect(refusedWith(fn () => app(SaveOpeningFigures::class)->handle([$figure((string) Str::uuid7())])))->toBe('figures|ledger.opening.account_invalid')
        ->and(refusedWith(fn () => app(SaveOpeningFigures::class)->handle([$figure($bank), $figure($bank, 2)])))->toBe('figures|ledger.opening.account_twice');

    // A figure of nothing is no figure; a second save replaces the first: changed, added, and dropped.
    openingFigures(['1100' => [Side::Debit, 100], '1510' => [Side::Debit, 50], '3100' => [Side::Credit, 150]]);
    app(SaveOpeningFigures::class)->handle([$figure($bank, 120), ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(120)], $figure(LedgerChart::account('5120')->id, 0)]);
    expect(array_map(fn (array $row): array => [$row['debit']->formatShort(), $row['credit']->formatShort()], OpeningReads::figures()))->toBe([
        $bank => ['120', '0'],
        LedgerChart::account('3100')->id => ['0', '120'],
    ]);

    // Only the accountant's (ledger.journal.post).
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect(fn () => openingFigures(['1100' => [Side::Debit, 1]]))->toThrow(AuthorizationException::class)
        ->and(fn () => app(PostOpeningJournal::class)->handle())->toThrow(AuthorizationException::class);
});

it('the check shows what is left on opening equity', function (): void {
    openingBooks();
    $pema = Student::factory()->create()->id;
    openingFigures(['1100' => [Side::Debit, 100_000], '1200' => [Side::Debit, 50_000], '3100' => [Side::Credit, 150_000]]);
    app(PostOpeningJournal::class)->handle();

    // Nothing of the receivable entered yet: all of it is still to enter, and sits on 3900.
    expect(openingCheck())->toBe([['1200' => '50,000'], '50,000']);

    // Fees brings in 42,000 of a student's arrears (P2): 8,000 still to enter.
    Postings::post(OpeningArrears::request((string) Str::uuid7(), $pema, Money::ngultrum(42_000), CarbonImmutable::parse('2027-01-01'), 'Owed in the old books'));
    expect(openingCheck())->toBe([['1200' => '8,000'], '8,000']);
});

it('opening equity is nothing when the typed trial balance balances and the control accounts agree', function (): void {
    openingBooks();
    $pema = Student::factory()->create()->id;
    $karma = Student::factory()->create()->id;
    $switchOver = CarbonImmutable::parse('2027-01-01');
    $chargeId = (string) Str::uuid7();

    // Fees' own opening documents: arrears (P2) and a credit (P7).
    Postings::post(OpeningArrears::request($chargeId, $pema, Money::ngultrum(42_000), $switchOver, 'Owed in the old books'));
    Postings::post(OpeningCredit::request((string) Str::uuid7(), $karma, Money::ngultrum(6_000), $switchOver, 'Paid ahead in the old books'));
    openingFigures(['1100' => [Side::Debit, 100_000], '1200' => [Side::Debit, 42_000], '2100' => [Side::Credit, 6_000], '3100' => [Side::Credit, 136_000]]);
    app(PostOpeningJournal::class)->handle();

    expect(openingCheck())->toBe([[], '0']);

    // An opening charge cancelled later (an ordinary posting on 3900, fees plan C15) shows on the receivable too.
    Postings::post(ChargeCancelled::opening((string) Str::uuid7(), $pema, Money::ngultrum(2_000), CarbonImmutable::parse('2027-02-05'), 'Not owed after all'));
    expect(openingCheck())->toBe([['1200' => '2,000'], '2,000']);
});

it('a second opening journal is refused until the first is reversed', function (): void {
    [$school] = openingBooks();
    openingFigures(['1100' => [Side::Debit, 100_000], '3100' => [Side::Credit, 100_000]]);
    $first = app(PostOpeningJournal::class)->handle();

    expect(refusedWith(fn () => app(PostOpeningJournal::class)->handle()))->toBe('form|ledger.opening.already_posted')
        ->and((OpeningReads::inForce()['journal_id'] ?? null))->toBe($first->id);

    // Reversed with a reason, dated the switch-over date while its month is open; then posted again, a new entry.
    $reversal = app(ReverseJournal::class)->handle($first->id, 'The bank was typed wrong');
    expect($reversal->entryDate->toDateString())->toBe('2027-01-01')
        ->and(OpeningReads::inForce())->toBeNull()
        ->and(refusedWith(fn () => app(ReverseJournal::class)->handle($first->id, 'Again')))->toBe('journal|ledger.reverse.already_reversed');
    $firstEntry = OpeningEntry::query()->sole();
    expect(dbStrings('select action from audit_events where subject_id = ? order by occurred_at, id', [$firstEntry->id]))->toBe(['ledger.journal.posted', 'ledger.journal.reversed']);

    openingFigures(['1100' => [Side::Debit, 90_000], '3100' => [Side::Credit, 90_000]]);
    $second = app(PostOpeningJournal::class)->handle();
    expect($second->id)->not->toBe($first->id)
        ->and(OpeningEntry::query()->count())->toBe(2)
        ->and((OpeningReads::inForce()['journal_id'] ?? null))->toBe($second->id)
        ->and(openingCheck())->toBe([[], '0']);

    // Another module's opening journal (kind opening too) is still corrected through its own document.
    $theirs = Postings::post(Postings::request([Postings::line('1510', Side::Debit, 100), Postings::line('3900', Side::Credit, 100)], '2027-01-01', kind: PostingKind::Opening));
    expect(refusedWith(fn () => app(ReverseJournal::class)->handle($theirs->id, 'Not ours')))->toBe('journal|ledger.reverse.by_document');

    // Reversing it needs ledger.journal.post.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect(fn () => app(ReverseJournal::class)->handle($second->id, 'Wrong'))->toThrow(AuthorizationException::class);
});

it('the opening surplus posts to accumulated surplus only in the opening journal', function (): void {
    openingBooks();
    openingFigures(['1100' => [Side::Debit, 80_000], '3100' => [Side::Credit, 80_000]]);
    $ref = app(PostOpeningJournal::class)->handle();
    expect(openingJournalLines($ref->id))->toBe([['1100', '80,000', '0'], ['3100', '0', '80,000']]);

    // A manual journal never does.
    $surplus = ManualJournals::draft([ManualJournals::line('3100', Side::Debit, 1_000), ManualJournals::line('3900', Side::Credit, 1_000)]);
    expect(refusedWith(fn () => app(PostManualJournal::class)->handle($surplus)))->toBe('form|ledger.surplus_opening_only');

    // The reversal of the opening journal takes it back.
    $reversal = app(ReverseJournal::class)->handle($ref->id, 'Typed wrong');
    expect(openingJournalLines($reversal->id))->toBe([['1100', '0', '80,000'], ['3100', '80,000', '0']]);
});

it('the figures are locked once the switch-over month is closed', function (): void {
    [, , $january] = openingBooks();
    openingFigures(['1100' => [Side::Debit, 100_000], '3100' => [Side::Credit, 100_000]]);
    $ref = app(PostOpeningJournal::class)->handle();
    app(ClosePeriod::class)->handle($january);

    expect(refusedWith(fn () => openingFigures(['1100' => [Side::Debit, 1]])))->toBe('form|ledger.opening.month_closed')
        ->and(refusedWith(fn () => app(ReverseJournal::class)->handle($ref->id, 'Too late')))->toBe('journal|ledger.opening.month_closed')
        ->and(OpeningFigure::query()->count())->toBe(2)
        ->and(Journal::query()->count())->toBe(1);

    expect(refusedWith(fn () => app(PostOpeningJournal::class)->handle()))->toBe('form|ledger.opening.month_closed');
});

it('refuses to post once the switch-over month is closed', function (): void {
    [, , $january] = openingBooks();
    openingFigures(['1100' => [Side::Debit, 100_000], '3100' => [Side::Credit, 100_000]]);
    app(ClosePeriod::class)->handle($january);

    expect(refusedWith(fn () => app(PostOpeningJournal::class)->handle()))->toBe('form|ledger.opening.month_closed')
        ->and(Journal::query()->count())->toBe(0)
        ->and(OpeningEntry::query()->count())->toBe(0);
});

it('is settled only when every account agrees and nothing is left on opening equity, though two errors cancel', function (): void {
    openingBooks();
    $pema = Student::factory()->create()->id;

    // The old trial balance typed out by Nu. 5,000 and the receivable not yet entered: 3900 reads nothing, but two
    // accounts' worth of error cancel (review I-1).
    openingFigures(['1100' => [Side::Debit, 100_000], '1200' => [Side::Debit, 5_000], '3100' => [Side::Credit, 100_000]]);
    $first = app(PostOpeningJournal::class)->handle();
    expect(openingCheck())->toBe([['1200' => '5,000'], '0'])
        ->and(openingSettled())->toBeFalse();

    // The receivable entered: it agrees, and the trial balance's own error now shows on 3900.
    Postings::post(OpeningArrears::request((string) Str::uuid7(), $pema, Money::ngultrum(5_000), CarbonImmutable::parse('2027-01-01'), 'Owed in the old books'));
    expect(openingCheck())->toBe([[], '5,000'])
        ->and(openingSettled())->toBeFalse();

    // Reverse, fix the figures, post again: settled.
    app(ReverseJournal::class)->handle($first->id, 'Surplus typed wrong');
    openingFigures(['1100' => [Side::Debit, 100_000], '1200' => [Side::Debit, 5_000], '3100' => [Side::Credit, 105_000]]);
    app(PostOpeningJournal::class)->handle();
    expect(openingCheck())->toBe([[], '0'])
        ->and(openingSettled())->toBeTrue();
});

it('refuses to change the figures while the opening journal is in force', function (): void {
    openingBooks();
    openingFigures(['1100' => [Side::Debit, 100_000], '3100' => [Side::Credit, 100_000]]);
    $ref = app(PostOpeningJournal::class)->handle();

    expect(refusedWith(fn () => openingFigures(['1100' => [Side::Debit, 90_000], '3100' => [Side::Credit, 90_000]])))->toBe('form|ledger.opening.posted_locked')
        ->and(OpeningReads::figures()[LedgerChart::account('1100')->id]['debit']->formatShort())->toBe('100,000');

    app(ReverseJournal::class)->handle($ref->id, 'The bank was typed wrong');
    openingFigures(['1100' => [Side::Debit, 90_000], '3100' => [Side::Credit, 90_000]]);
    expect(OpeningReads::figures()[LedgerChart::account('1100')->id]['debit']->formatShort())->toBe('90,000');
});

it('refuses a figure on an account that no longer takes postings, saying to clear it, and on opening equity itself', function (): void {
    openingBooks();
    openingFigures(['1100' => [Side::Debit, 100_000], '1510' => [Side::Debit, 20_000], '3100' => [Side::Credit, 120_000]]);
    app(ArchiveAccount::class)->handle(LedgerChart::account('1510'));

    // The figure saved before is refused when the journal is posted, and when the figures are saved again with it.
    expect(refusedWith(fn () => app(PostOpeningJournal::class)->handle()))->toBe('form|ledger.opening.account_not_postable')
        ->and(refusedWith(fn () => openingFigures(['1100' => [Side::Debit, 100_000], '1510' => [Side::Debit, 20_000], '3100' => [Side::Credit, 120_000]])))->toBe('figures|ledger.opening.account_not_postable')
        // A group never takes postings either.
        ->and(refusedWith(fn () => openingFigures(['1000' => [Side::Debit, 1]])))->toBe('figures|ledger.opening.account_not_postable')
        // 3900 is what the system works out; the old books have no such account.
        ->and(refusedWith(fn () => openingFigures(['3900' => [Side::Credit, 1]])))->toBe('figures|ledger.opening.opening_equity_typed');

    // Cleared, it saves and posts.
    openingFigures(['1100' => [Side::Debit, 100_000], '3100' => [Side::Credit, 100_000]]);
    expect(openingJournalLines(app(PostOpeningJournal::class)->handle()->id))->toBe([['1100', '100,000', '0'], ['3100', '0', '100,000']]);
});

it('shows salaries payable entered by a manual journal against opening equity on its check row', function (): void {
    [$school, $accountant] = openingBooks();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $karma = Staff::factory()->create(['name' => 'Karma Wangdi', 'staff_no' => 'ST-07']);
    openingFigures(['1100' => [Side::Debit, 100_000], '2300' => [Side::Credit, 10_000], '3100' => [Side::Credit, 90_000]]);
    app(PostOpeningJournal::class)->handle();
    expect(openingCheck())->toBe([['2300' => '-10,000'], '10,000']);

    // Staff have no opening document: a manual journal on the switch-over date, approved by the principal.
    $draft = ManualJournals::draft([ManualJournals::line('3900', Side::Debit, 1_000_000), ManualJournals::line('2300', Side::Credit, 1_000_000, new PartyRef(PartyKind::Staff, $karma->id))], date: '2027-01-01', override: 'December salary owed in the old books');
    app(SubmitJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($draft);
    ActsInSchool::signedIn($school, $accountant);
    app(PostManualJournal::class)->handle($draft);

    expect(openingCheck())->toBe([[], '0'])
        ->and(openingSettled())->toBeTrue();
});

it('refuses to post a figure saved on opening equity before the screen refused one (phase L review m2)', function (): void {
    openingBooks();
    openingFigures(['1100' => [Side::Debit, 100_000], '3100' => [Side::Credit, 100_000]]);
    // Only data from before L4's fix round can hold one: written here as it was then.
    OpeningFigure::query()->create(['account_id' => LedgerChart::account('3900')->id, 'debit_amount' => Money::zero(), 'credit_amount' => Money::ngultrum(5_000)]);

    expect(refusedWith(fn () => app(PostOpeningJournal::class)->handle()))->toBe('form|ledger.opening.opening_equity_typed')
        ->and(OpeningReads::inForce())->toBeNull();
});

it('answers whether the opening is settled in one read, as the screen and the close use it (phase L review m3)', function (): void {
    openingBooks();
    expect(OpeningReads::settled())->toBeTrue();

    // Typed and not posted; then a figure on receivable that no student's opening balance makes yet.
    openingFigures(['1100' => [Side::Debit, 100_000], '3100' => [Side::Credit, 100_000]]);
    expect(OpeningReads::settled())->toBeFalse();
    openingFigures(['1100' => [Side::Debit, 100_000], '1200' => [Side::Debit, 5_000], '3100' => [Side::Credit, 105_000]]);
    app(PostOpeningJournal::class)->handle();
    expect(OpeningReads::settled())->toBeFalse()->toBe(openingSettled());

    // Reversed, retyped without it and posted again: settled.
    app(ReverseJournal::class)->handle(OpeningReads::inForce()['journal_id'] ?? '', 'Receivable comes from the students');
    openingFigures(['1100' => [Side::Debit, 100_000], '3100' => [Side::Credit, 100_000]]);
    app(PostOpeningJournal::class)->handle();
    expect(OpeningReads::settled())->toBeTrue()->toBe(openingSettled());
});
