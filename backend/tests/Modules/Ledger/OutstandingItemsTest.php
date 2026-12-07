<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\RecordOutstandingItems;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Actions\VoidOutstandingItems;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\OutstandingDirection;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\LedgerSourceReferences;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;

/*
 * A bank's outstanding items at switch-over (Phase F review I-3, controller's ruling). The old books' bank figure
 * already holds the cheques written and not yet presented and the deposits not yet credited; the bank's own statement
 * does not. So the accountant enters the bank's statement balance at switch-over and the list of those items, which
 * must tie: statement balance, less the cheques, plus the deposits, is the bank's typed figure. Each item posts as its
 * own journal on the bank against Opening balance equity (3900), dated the switch-over date, a money line the matcher
 * and a match by hand can take when it presents; one more journal, kind opening, carries their net back, so it counts
 * as cleared. The bank's book balance, the opening check and 3900 do not move.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-02-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A school switched over on 1 January 2027, its accountant signed in, with the figures typed: the bank Nu. 100,000. */
function oiBooks(int $bank = 100_000, Side $bankSide = Side::Debit): School
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);
    $signed = $bankSide === Side::Debit ? $bank : -$bank;
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => $bankSide, 'amount' => Money::ngultrum($bank)],
        ['account_id' => LedgerChart::account('1510')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(20_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(20_000 + $signed)],
    ]);

    return $school;
}

/**
 * An item as RecordOutstandingItems takes it.
 *
 * @return array{date: CarbonImmutable, reference: ?string, description: ?string, direction: OutstandingDirection, amount: Money}
 */
function oiItem(OutstandingDirection $direction, int $ngultrum, ?string $reference, ?string $description = 'Cheque to a supplier', string $date = '2026-12-28'): array
{
    return ['date' => CarbonImmutable::parse($date), 'reference' => $reference, 'description' => $description, 'direction' => $direction, 'amount' => Money::ngultrum($ngultrum)];
}

/**
 * The bank's statement balance of Nu. 104,500, a cheque CHQ-1001 of Nu. 5,000 not yet presented and a deposit DEP-9 of
 * Nu. 500 not yet credited: 104,500 - 5,000 + 500 = 100,000, the typed figure.
 *
 * @param  list<array{date: CarbonImmutable, reference: ?string, description: ?string, direction: OutstandingDirection, amount: Money}>|null  $items
 */
function oiRecord(int $statement = 104_500, ?array $items = null, string $code = '1100'): OutstandingList
{
    return app(RecordOutstandingItems::class)->handle(LedgerChart::account($code)->id, Money::ngultrum($statement), $items ?? [
        oiItem(OutstandingDirection::Out, 5_000, 'CHQ-1001'),
        oiItem(OutstandingDirection::In, 500, 'DEP-9', 'Fees banked on the last day', '2026-12-31'),
    ]);
}

/**
 * The lines of the journal posted for ($type, $id, $event) as [code, debit, credit, memo], in line order, and the
 * journal.
 *
 * @return array{Journal, list<array{string, string, string, string|null}>}
 */
function oiJournal(string $type, string $id, string $event = 'posted'): array
{
    $journal = Journal::query()->where('source_type', $type)->where('source_id', $id)->where('source_event', $event)->sole();

    return [$journal, array_values(JournalLine::query()->where('journal_id', $journal->id)->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [LedgerAccount::query()->whereKey($line->account_id)->sole()->code, $line->debit_amount->formatShort(), $line->credit_amount->formatShort(), $line->memo])->all())];
}

/** The bank's balance in the books, debit less credit, over every date. */
function oiBankBalance(): Money
{
    $lines = JournalLine::query()->where('account_id', LedgerChart::account('1100')->id)->get();

    return Money::sum($lines->map(fn (JournalLine $l): Money => $l->debit_amount)->all())->minusAllowingNegative(Money::sum($lines->map(fn (JournalLine $l): Money => $l->credit_amount)->all()));
}

it('posts each outstanding item as its own journal and their net back as cleared, leaving the books and the opening check as they were', function (): void {
    oiBooks();
    app(PostOpeningJournal::class)->handle();
    expect(OpeningReads::settled())->toBeTrue();

    $list = oiRecord();
    [$cheque, $deposit] = OutstandingItem::query()->where('outstanding_list_id', $list->id)->orderBy('line_no')->get()->all();

    // The cheque: money out of the bank, against 3900, on the switch-over date, not an opening journal.
    [$journal, $lines] = oiJournal(OutstandingItem::SOURCE_TYPE, $cheque->id);
    expect($journal->kind)->toBe(JournalKind::Normal)
        ->and($journal->entry_date->toDateString())->toBe('2027-01-01')
        ->and($lines)->toBe([['1100', '0', '5,000', 'Cheque to a supplier'], ['3900', '5,000', '0', null]]);
    // The deposit: money in.
    expect(oiJournal(OutstandingItem::SOURCE_TYPE, $deposit->id)[1])->toBe([['1100', '500', '0', 'Fees banked on the last day'], ['3900', '0', '500', null]]);
    // Their net back, kind opening: the bank's cleared opening is now the statement's 104,500.
    [$contra, $contraLines] = oiJournal(OutstandingList::SOURCE_TYPE, $list->id);
    expect($contra->kind)->toBe(JournalKind::Opening)
        ->and($contra->entry_date->toDateString())->toBe('2027-01-01')
        ->and($contraLines)->toBe([['1100', '4,500', '0', null], ['3900', '0', '4,500', null]]);

    // The book balance, the opening check and 3900 are as they were.
    expect(oiBankBalance()->equals(Money::ngultrum(100_000)))->toBeTrue()
        ->and(OpeningReads::settled())->toBeTrue()
        ->and(OpeningReads::openingEquity()->isZero())->toBeTrue();

    // The money lines: the opening journal's and the net back are cleared; each item is a line to match.
    $money = app(MoneyLines::class)->on(LedgerChart::account('1100')->id, null, CarbonImmutable::parse('2027-12-31'));
    $cleared = array_values(array_map(fn (MoneyLine $line): string => $line->amount->formatShort(), array_filter($money, fn (MoneyLine $line): bool => $line->opening)));
    $open = array_values(array_map(fn (MoneyLine $line): array => [$line->side, $line->amount->formatShort(), $line->description], array_filter($money, fn (MoneyLine $line): bool => ! $line->opening && ! $line->cancelled)));
    expect($cleared)->toBe(['100,000', '4,500'])
        ->and($open)->toBe([[Side::Credit, '5,000', 'Cheque to a supplier'], [Side::Debit, '500', 'Fees banked on the last day']]);

    // The matcher meets each by its reference.
    expect(app(LedgerSourceReferences::class)->referenceKeys([OutstandingItem::SOURCE_TYPE => [$cheque->id, $deposit->id]]))
        ->toBe([OutstandingItem::SOURCE_TYPE => [$cheque->id => 'CHQ1001', $deposit->id => 'DEP9']])
        ->and(array_any(iterator_to_array(app()->tagged(SourceReferences::TAG)), fn (mixed $references): bool => $references instanceof LedgerSourceReferences))->toBeTrue();

    // Audited, and none of the journals is reversed on its own.
    expect(dbStrings('select action from audit_events where subject_id = ?', [$list->id]))->toBe([RecordOutstandingItems::AUDIT])
        ->and(refusedWith(fn () => app(ReverseJournal::class)->handle($journal->id, 'Wrong')))->toBe('journal|ledger.reverse.by_document')
        ->and(refusedWith(fn () => app(ReverseJournal::class)->handle($contra->id, 'Wrong')))->toBe('journal|ledger.reverse.by_document');
});

it('may be recorded before the opening journal, and an overdrawn bank ties too', function (): void {
    // Overdrawn by 2,000 in the old books; the bank says 1,000 overdrawn; a cheque of 1,000 not yet presented.
    oiBooks(2_000, Side::Credit);
    $list = oiRecord(-1_000, [oiItem(OutstandingDirection::Out, 1_000, '77')]);
    expect($list->statement_side)->toBe(Side::Credit)
        ->and($list->statement_amount->equals(Money::ngultrum(1_000)))->toBeTrue()
        ->and(oiJournal(OutstandingList::SOURCE_TYPE, $list->id)[1])->toBe([['1100', '1,000', '0', null], ['3900', '0', '1,000', null]]);

    app(PostOpeningJournal::class)->handle();
    expect(oiBankBalance()->equals(Money::ngultrum(-2_000)))->toBeTrue()
        ->and(OpeningReads::settled())->toBeTrue();
});

it('needs no net back when the items cancel out', function (): void {
    oiBooks();
    $list = oiRecord(100_000, [oiItem(OutstandingDirection::Out, 700, '1'), oiItem(OutstandingDirection::In, 700, '2')]);

    expect(Journal::query()->where('source_type', OutstandingList::SOURCE_TYPE)->where('source_id', $list->id)->exists())->toBeFalse()
        ->and(Journal::query()->where('source_type', OutstandingItem::SOURCE_TYPE)->count())->toBe(2)
        ->and(OpeningReads::openingEquity()->isZero())->toBeTrue();
});

it('refuses a list that does not tie to the typed figure, and every other bad list, posting nothing', function (): void {
    oiBooks();

    // 104,000 - 5,000 + 500 is 99,500, not the 100,000 typed.
    expect(refusedWith(fn () => oiRecord(104_000)))->toBe('statement|ledger.outstanding.not_tied')
        // Cash on hand is no bank, and the bank must be one of the school's accounts.
        ->and(refusedWith(fn () => oiRecord(code: '1010')))->toBe('account|ledger.outstanding.not_a_bank')
        ->and(refusedWith(fn () => app(RecordOutstandingItems::class)->handle('not-a-uuid', Money::ngultrum(1), [oiItem(OutstandingDirection::In, 1, 'x')])))->toBe('account|ledger.outstanding.not_a_bank')
        ->and(refusedWith(fn () => oiRecord(100_000, [])))->toBe('items|ledger.outstanding.none')
        // An item is outstanding at switch-over: dated before it.
        ->and(refusedWith(fn () => oiRecord(105_000, [oiItem(OutstandingDirection::Out, 5_000, '1', date: '2027-01-02')])))->toBe('items.0.date|ledger.outstanding.date_after_switch_over')
        // The old books end the day before the switch-over: an item of the switch-over day itself is in the new books.
        ->and(refusedWith(fn () => oiRecord(105_000, [oiItem(OutstandingDirection::Out, 5_000, '1', date: '2027-01-01')])))->toBe('items.0.date|ledger.outstanding.date_after_switch_over')
        ->and(refusedWith(fn () => oiRecord(105_000, [oiItem(OutstandingDirection::Out, 5_000, '1', '  ')])))->toBe('items.0.description|ledger.outstanding.description_required')
        ->and(refusedWith(fn () => oiRecord(100_000, [oiItem(OutstandingDirection::Out, 0, '1')])))->toBe('items.0.amount|ledger.outstanding.amount_required');
    expect(OutstandingList::query()->count())->toBe(0)
        ->and(Journal::query()->count())->toBe(0);

    // A figure of nothing on the bank: the list must come to nothing.
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1510')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(20_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(20_000)],
    ]);
    expect(refusedWith(fn () => oiRecord()))->toBe('statement|ledger.outstanding.not_tied');
    oiRecord(4_500);

    // One list stands on a bank at a time.
    expect(refusedWith(fn () => oiRecord(4_500)))->toBe('account|ledger.outstanding.already');
});

it('is the accountant\'s, and is refused once the switch-over month is closed', function (): void {
    $school = oiBooks();

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect(fn () => oiRecord())->toThrow(AuthorizationException::class);

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    $list = oiRecord();
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail());
    expect(refusedWith(fn () => app(VoidOutstandingItems::class)->handle($list, 'Typed wrong')))->toBe('form|ledger.opening.month_closed')
        ->and(refusedWith(fn () => oiRecord(code: '1100')))->toBe('form|ledger.opening.month_closed');
});

it('voids a list by reversing every journal it posted; while it stands the bank figure is fixed', function (): void {
    oiBooks();
    $list = oiRecord();
    $items = array_values(OutstandingItem::query()->where('outstanding_list_id', $list->id)->get()->map(fn (OutstandingItem $item): string => $item->id)->all());

    // The bank's figure may not change under a standing list; the other figures may.
    $retype = fn (int $bank) => app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum($bank)],
        ['account_id' => LedgerChart::account('1510')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(30_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(30_000 + $bank)],
    ]);
    expect(refusedWith(fn () => $retype(90_000)))->toBe('figures|ledger.outstanding.figure_fixed');
    $retype(100_000);

    expect(refusedWith(fn () => app(VoidOutstandingItems::class)->handle($list, ' ')))->toBe('reason|ledger.outstanding.void.reason_required');
    app(VoidOutstandingItems::class)->handle($list, 'The cheque was presented before the switch-over');

    $list->refresh();
    expect($list->voided_at)->not->toBeNull()
        ->and($list->void_reason)->toBe('The cheque was presented before the switch-over');
    foreach ([...array_map(fn (string $id): array => [OutstandingItem::SOURCE_TYPE, $id], $items), [OutstandingList::SOURCE_TYPE, $list->id]] as [$type, $id]) {
        [$reversal] = oiJournal($type, $id, VoidOutstandingItems::EVENT);
        expect($reversal->kind)->toBe(JournalKind::Reversal)
            ->and($reversal->entry_date->toDateString())->toBe('2027-01-01');
    }
    expect(oiBankBalance()->isZero())->toBeTrue()
        ->and(OpeningReads::openingEquity()->isZero())->toBeTrue()
        ->and(dbStrings('select action from audit_events where subject_id = ? order by occurred_at, id', [$list->id]))->toBe([RecordOutstandingItems::AUDIT, VoidOutstandingItems::AUDIT])
        ->and(refusedWith(fn () => app(VoidOutstandingItems::class)->handle($list, 'Again')))->toBe('list|ledger.outstanding.void.already_voided');

    // Voided, the bank's figure may change, and a list may be recorded again.
    $retype(90_000);
    oiRecord(94_500);
    expect(OutstandingList::query()->whereNull('voided_at')->count())->toBe(1);
});

it('takes the list\'s own row before the switch-over month to void it, as the written lock order says (re-review minor 3)', function (): void {
    oiBooks();
    $list = oiRecord();

    $locks = LockOrder::record(fn () => app(VoidOutstandingItems::class)->handle($list, 'Typed wrong'));

    expect(array_slice($locks, 0, 2))->toBe(['ledger_outstanding_lists update', 'fiscal_periods share']);
});
