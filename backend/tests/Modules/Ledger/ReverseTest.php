<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Platform\Authorization\Role;
use App\Platform\Database\NotInTransaction;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Postings;

/*
 * Poster::reverse (ARCHITECTURE 4.3, design 3.14): the mirror journal, once, dated into an open month.
 */

/** The school's 2027 books with an accountant signed in. */
function reverseBooks(): School
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return $school;
}

/**
 * The lines of a journal as [account code, debit, credit, party kind, party id, memo], in line order.
 *
 * @return list<array{string, int, int, PartyKind|null, string|null, string|null}>
 */
function linesOf(string $journalId): array
{
    return array_values(array_map(fn (JournalLine $line): array => [
        $line->account()->firstOrFail()->code, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum,
        $line->party_kind, $line->party_id, $line->memo,
    ], Journal::query()->findOrFail($journalId)->lines()->get()->all()));
}

it('reverse mirrors the lines and parties', function (): void {
    reverseBooks();
    $student = (string) Str::uuid7();
    $sibling = (string) Str::uuid7();
    $request = Postings::request([
        Postings::line('1100', Side::Debit, 1_500_000, memo: 'mBoB 777'),
        Postings::line('fees.receivable', Side::Credit, 1_000_000, $student, 'Tuition'),
        Postings::line('fees.receivable', Side::Credit, 300_000, $sibling),
        Postings::line('fees.advance', Side::Credit, 200_000, $student),
    ], '2027-01-20');
    $original = Postings::post($request);

    $reversal = Postings::reverse($original, event: 'voided', reason: '  Bounced transfer  ');
    $journal = Journal::query()->findOrFail($reversal->id);

    expect($journal->kind)->toBe(JournalKind::Reversal)
        ->and($journal->reverses_journal_id)->toBe($original->id)
        ->and([$journal->source_type, $journal->source_id, $journal->source_event])->toBe(['tests.source', $request->sourceId, 'voided'])
        ->and($journal->entry_date->toDateString())->toBe('2027-01-20')
        ->and($reversal->entryDate->toDateString())->toBe('2027-01-20')
        ->and($reversal->journalNo)->toBe('JV-2027-000002')
        ->and($journal->description)->toBe('Reversal of JV-2027-000001: Bounced transfer')
        ->and($journal->total_amount->chhetrum)->toBe(1_500_000)
        ->and(linesOf($reversal->id))->toBe([
            ['1100', 0, 1_500_000, null, null, 'mBoB 777'],
            ['1200', 1_000_000, 0, PartyKind::Student, $student, 'Tuition'],
            ['1200', 300_000, 0, PartyKind::Student, $sibling, null],
            ['2100', 200_000, 0, PartyKind::Student, $student, null],
        ]);

    // The two together leave nothing on any party.
    $balances = app(PartyBalances::class);
    expect($balances->balance('fees.receivable', PartyKind::Student, $student)->chhetrum)->toBe(0)
        ->and($balances->balance('fees.advance', PartyKind::Student, $student)->chhetrum)->toBe(0)
        ->and($balances->balance('fees.receivable', PartyKind::Student, $sibling)->chhetrum)->toBe(0);
});

it('reverse dates into the open period when the original\'s is closed', function (): void {
    reverseBooks();
    $january = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-20'));
    $another = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-21'));
    $third = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-22'));
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail());
    http()->travelTo('2027-03-10 12:00:00');

    // No date given: the school's today, since January is closed.
    expect(Postings::reverse($january)->entryDate->toDateString())->toBe('2027-03-10')
        // A date given is used as it is, when its month is open...
        ->and(Postings::reverse($another, '2027-02-05')->entryDate->toDateString())->toBe('2027-02-05')
        // ...and refused on the date when it is not.
        ->and(refusedWith(fn () => Postings::reverse($third, '2027-01-31')))->toBe('entry_date|ledger.period_closed');
});

it('refuses a reversal dated before the journal it reverses', function (): void {
    reverseBooks();
    $original = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-02-10'));

    expect(refusedWith(fn () => Postings::reverse($original, '2027-02-09')))->toBe('entry_date|ledger.reversal.before_original')
        ->and(Journal::query()->count())->toBe(1)
        // Its own day is fine.
        ->and(Postings::reverse($original, '2027-02-10')->entryDate->toDateString())->toBe('2027-02-10');
});

it('finds a journal posted earlier by its source key alone, and reverses it after its month is closed', function (): void {
    reverseBooks();
    $sourceId = (string) Str::uuid7();
    $original = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-20', $sourceId));
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail());
    http()->travelTo('2027-03-10 12:00:00');

    // A module keeps no journal id (its facts are insert-only, design 3.6): the source key is how it asks again.
    $found = app(SourceJournals::class)->journal('tests.source', $sourceId, 'recorded');
    expect($found)->toEqual($original)
        ->and(app(SourceJournals::class)->journal('tests.source', $sourceId, 'voided'))->toBeNull()
        ->and(app(SourceJournals::class)->journal('tests.other', $sourceId, 'recorded'))->toBeNull()
        ->and(app(SourceJournals::class)->journal('tests.source', (string) Str::uuid7(), 'recorded'))->toBeNull()
        // A replay of post() is refused once the month is closed; the reversal from the ref found goes to today.
        ->and(Postings::reverse($found ?? throw new LogicException('not found'))->entryDate->toDateString())->toBe('2027-03-10');

    // And the reversal is found by its own key.
    expect(app(SourceJournals::class)->journal('tests.source', $sourceId, 'voided')?->entryDate->toDateString())->toBe('2027-03-10');
});

it('finds the journals of many sources of one type and event in one read', function (): void {
    reverseBooks();
    [$a, $b, $c] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    $first = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-20', $a));
    Postings::post(Postings::charge((string) Str::uuid7(), 200, '2027-01-21', $b));
    $third = Postings::post(Postings::charge((string) Str::uuid7(), 300, '2027-01-22', $c));

    $found = app(SourceJournals::class)->journals('tests.source', [$a, $c, (string) Str::uuid7()], 'recorded');
    ksort($found);
    $expected = [$a => $first, $c => $third];
    ksort($expected);
    expect($found)->toEqual($expected)
        ->and(app(SourceJournals::class)->journals('tests.source', [$a], 'voided'))->toBe([])
        ->and(app(SourceJournals::class)->journals('tests.other', [$a], 'recorded'))->toBe([])
        ->and(app(SourceJournals::class)->journals('tests.source', [], 'recorded'))->toBe([]);
});

it('reverses a journal once and refuses a second reversal', function (): void {
    reverseBooks();
    $original = Postings::post(Postings::charge((string) Str::uuid7(), 1_400_000));

    expect(refusedWith(fn () => Postings::reverse($original, reason: '   ')))->toBe('reason|ledger.reversal.reason_required');

    $reversal = Postings::reverse($original, event: 'voided');

    // The same reversal asked again (a retry) is the one already posted, whatever date or reason it carries.
    expect(Postings::reverse($original, '2027-02-01', 'voided', 'Again'))->toEqual($reversal)
        // Any other is a second reversal.
        ->and(refusedWith(fn () => Postings::reverse($original, event: 'cancelled')))->toBe('form|ledger.already_reversed')
        ->and(Journal::query()->count())->toBe(2)
        ->and(Postings::post(Postings::charge((string) Str::uuid7(), 100))->journalNo)->toBe('JV-2027-000003');
});

it('refuses a reversal under a source event the source already used', function (): void {
    reverseBooks();
    $original = Postings::post(Postings::charge((string) Str::uuid7(), 100));

    // `recorded` is the original's own key: another payload under it is a conflict, not a reversal.
    expect(refusedWith(fn () => Postings::reverse($original, event: 'recorded')))->toBe('form|ledger.source_conflict')
        ->and(Journal::query()->count())->toBe(1);
});

it('decides whether a reversal may be reversed, and lets an opening journal\'s reversal carry 3100', function (): void {
    reverseBooks();

    // A reversal is final: correcting it is a new posting under a new source event (ARCHITECTURE 4.3).
    $reversal = Postings::reverse(Postings::post(Postings::charge((string) Str::uuid7(), 100)));
    expect(refusedWith(fn () => Postings::reverse($reversal, event: 'restored')))->toBe('form|ledger.reversal_not_reversible');

    // An opening journal carries the old books' surplus; its reversal takes it back, though it is a reversal.
    $opening = Postings::post(Postings::request([
        Postings::line('3900', Side::Debit, 500_000),
        Postings::line('3100', Side::Credit, 500_000),
    ], '2027-01-01', kind: PostingKind::Opening));
    $undone = Postings::reverse($opening);

    expect(Journal::query()->findOrFail($undone->id)->kind)->toBe(JournalKind::Reversal)
        ->and(linesOf($undone->id))->toBe([
            ['3900', 0, 500_000, null, null, null],
            ['3100', 500_000, 0, null, null, null],
        ]);
});

it('reverses the journal of a source key in one call, on the reversal day the month lock holds (review I3)', function (): void {
    reverseBooks();
    $sourceId = (string) Str::uuid7();
    $original = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-20', $sourceId));
    $poster = app(Poster::class);

    expect(fn () => $poster->reverseSource('tests.source', $sourceId, 'recorded', 'Entered twice', 'voided'))->toThrow(NotInTransaction::class, 'Poster::reverseSource()')
        ->and(fn () => DB::transaction(fn () => $poster->reverseSource('tests.source', (string) Str::uuid7(), 'recorded', 'Entered twice', 'voided')))->toThrow(LogicException::class, 'is missing');

    // January open: on the original's day; closed: on today.
    http()->travelTo('2027-03-10 12:00:00');
    expect(DB::transaction(fn () => $poster->reverseSource('tests.source', $sourceId, 'recorded', 'Entered twice', 'voided'))->entryDate->toDateString())->toBe('2027-01-20');

    $later = (string) Str::uuid7();
    Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-21', $later));
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail());
    $reversal = DB::transaction(fn () => $poster->reverseSource('tests.source', $later, 'recorded', 'Entered twice', 'voided'));
    expect($reversal->entryDate->toDateString())->toBe('2027-03-10')
        ->and(app(SourceJournals::class)->journal('tests.source', $later, 'voided'))->toEqual($reversal)
        ->and($original->entryDate->toDateString())->toBe('2027-01-20');
});
