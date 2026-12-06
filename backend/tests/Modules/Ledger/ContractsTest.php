<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\MoneyAccountOption;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\AccountMapping;
use App\Platform\Authorization\Role;
use App\Platform\Database\NotInTransaction;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * What the posting modules read of the books, through the ledger's contracts only.
 */

/** @return array{string, string, MoneyKind} */
function shownOption(mixed $option): array
{
    return $option instanceof MoneyAccountOption ? [$option->code, $option->name, $option->kind] : throw new LogicException('Not a money account option.');
}

it('lists money accounts by kind for pickers', function (): void {
    $school = School::factory()->create();
    booksOf($school);
    ActsInSchool::accountant($school);
    $second = app(AddBankAccount::class)->handle('Second bank');
    app(ArchiveAccount::class)->handle(LedgerChart::account('1020'));
    $accounts = app(MoneyAccounts::class);
    $shown = fn (array $options): array => array_map(shownOption(...), $options);

    expect($shown($accounts->list()))->toBe([
        ['1010', 'Cash on hand', MoneyKind::Cash],
        ['1100', 'Bank account 1', MoneyKind::Bank],
        [$second->code, 'Second bank', MoneyKind::Bank],
    ])
        ->and($shown($accounts->list(MoneyKind::Bank)))->toBe([['1100', 'Bank account 1', MoneyKind::Bank], [$second->code, 'Second bank', MoneyKind::Bank]])
        ->and($accounts->list(MoneyKind::PettyCash))->toBe([])
        ->and($accounts->list()[0]->id)->toBe(LedgerChart::account('1010')->id);

    expect($accounts->isMoneyAccount(LedgerChart::account('1100')->id))->toBeTrue()
        ->and($accounts->isMoneyAccount(LedgerChart::account('1100')->id, MoneyKind::Bank))->toBeTrue()
        ->and($accounts->isMoneyAccount(LedgerChart::account('1100')->id, MoneyKind::Cash))->toBeFalse()
        // Archived, not money, a group, or no account at all.
        ->and($accounts->isMoneyAccount(LedgerChart::account('1020')->id))->toBeFalse()
        ->and($accounts->isMoneyAccount(LedgerChart::account('1200')->id))->toBeFalse()
        ->and($accounts->isMoneyAccount(LedgerChart::account('1000')->id))->toBeFalse()
        ->and($accounts->isMoneyAccount('not-an-id'))->toBeFalse()
        // Any of several kinds; an empty list names no kind, a programming error, never "no account" (E4 re-review N4).
        ->and($accounts->isMoneyAccount(LedgerChart::account('1100')->id, [MoneyKind::Cash, MoneyKind::Bank]))->toBeTrue()
        // @phpstan-ignore argument.type (the empty list the contract's type forbids, as a caller might still pass it)
        ->and(fn () => $accounts->isMoneyAccount(LedgerChart::account('1100')->id, []))->toThrow(LogicException::class);

    // Another school's money accounts are not this school's.
    $other = LedgerChart::account('1100')->id;
    booksOf(School::factory()->create());
    expect(app(MoneyAccounts::class)->isMoneyAccount($other))->toBeFalse();
});

it('gives a student\'s balance on a control account', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    booksOf($school);
    [$student, $other] = [(string) Str::uuid7(), (string) Str::uuid7()];

    Postings::post(Postings::charge($student, 1_400_000, '2027-01-10'));
    Postings::post(Postings::charge($other, 700_000, '2027-01-10'));
    // Paid 2,000,000 on 5 February: 1,400,000 settles the charge, 600,000 is held in advance.
    Postings::post(Postings::request([
        Postings::line('1100', Side::Debit, 2_000_000),
        Postings::line('fees.receivable', Side::Credit, 1_400_000, $student),
        Postings::line('fees.advance', Side::Credit, 600_000, $student),
    ], '2027-02-05'));
    Postings::post(Postings::charge($student, 1_400_000, '2027-02-10'));

    $balances = app(PartyBalances::class);
    $owed = fn (?string $asOf = null, string $who = ''): int => $balances->balance('fees.receivable', PartyKind::Student, $who === '' ? $student : $who, $asOf === null ? null : CarbonImmutable::parse($asOf))->chhetrum;

    expect($owed())->toBe(1_400_000)
        ->and($owed('2027-01-31'))->toBe(1_400_000)
        ->and($owed('2027-02-05'))->toBe(0)
        ->and($owed('2027-01-09'))->toBe(0)
        ->and($owed(who: $other))->toBe(700_000)
        // Fees received in advance is a liability: what is held for the student reads positive.
        ->and($balances->balance('fees.advance', PartyKind::Student, $student)->chhetrum)->toBe(600_000)
        // Another kind of party, an id that is no party, nothing posted.
        ->and($balances->balance('fees.receivable', PartyKind::Supplier, $student)->chhetrum)->toBe(0)
        ->and($balances->balance('fees.receivable', PartyKind::Student, 'nobody')->chhetrum)->toBe(0)
        ->and($balances->balance('fees.receivable', PartyKind::Student, (string) Str::uuid7())->chhetrum)->toBe(0)
        // A mapping the school has not set up is a programming error on a read, not a refusal of the user's.
        ->and(fn () => $balances->balance('fees.unknown', PartyKind::Student, $student))->toThrow(LogicException::class, 'fees.unknown');

    // Paid beyond what is charged, the receivable reads negative (the Allocator never does this; the sign is honest).
    Postings::post(Postings::request([
        Postings::line('1010', Side::Debit, 1_500_000),
        Postings::line('fees.receivable', Side::Credit, 1_500_000, $student),
    ], '2027-02-11'));
    expect($owed())->toBe(-100_000);

    expect(AccountMapping::query()->where('mapping_key', 'fees.receivable')->exists())->toBeTrue();

    // Another school sees nothing of this school's student.
    booksOf(School::factory()->create());
    expect(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $student)->chhetrum)->toBe(0);
});

it('gives every party\'s balance on a control account in one read, leaving out those at nothing', function (): void {
    booksOf(School::factory()->create());
    [$owes, $paid, $over] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];

    Postings::post(Postings::charge($owes, 1_400_000, '2027-01-10'));
    Postings::post(Postings::charge($paid, 700_000, '2027-01-10'));
    // One payment settles $paid, and credits $over, who was never charged: the direction a per-student walk misses.
    Postings::post(Postings::request([
        Postings::line('1100', Side::Debit, 900_000),
        Postings::line('fees.receivable', Side::Credit, 700_000, $paid),
        Postings::line('fees.receivable', Side::Credit, 200_000, $over),
    ], '2027-02-05'));

    $balances = app(PartyBalances::class);
    $all = fn (?string $asOf = null): array => array_map(fn (Money $money): int => $money->chhetrum, $balances->balances('fees.receivable', PartyKind::Student, $asOf === null ? null : CarbonImmutable::parse($asOf)));

    expect($all())->toEqualCanonicalizing([$owes => 1_400_000, $over => -200_000])
        ->and(array_keys($all()))->not->toContain($paid)
        ->and($all('2027-01-31'))->toEqualCanonicalizing([$owes => 1_400_000, $paid => 700_000])
        ->and($all('2027-01-09'))->toBe([])
        // A liability reads credit-positive; another kind of party has none here.
        ->and($balances->balances('fees.advance', PartyKind::Student))->toBe([])
        ->and($balances->balances('fees.receivable', PartyKind::Supplier))->toBe([])
        ->and(fn () => $balances->balances('fees.unknown', PartyKind::Student))->toThrow(LogicException::class, 'fees.unknown');

    // Each one agrees with the one-party read.
    foreach ($balances->balances('fees.receivable', PartyKind::Student) as $party => $balance) {
        expect($balance->chhetrum)->toBe($balances->balance('fees.receivable', PartyKind::Student, $party)->chhetrum);
    }
});

it('counts the journals of a source type per document and event, for a module\'s check that each document has its journal', function (): void {
    booksOf(School::factory()->create());
    [$first, $second] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $charge = Postings::post(Postings::charge((string) Str::uuid7(), 100, sourceId: $first));
    Postings::post(Postings::charge((string) Str::uuid7(), 100, sourceId: $second));
    Postings::reverse($charge);

    expect(app(SourceJournals::class)->counts('tests.source'))->toEqualCanonicalizing([$first => ['recorded' => 1, 'voided' => 1], $second => ['recorded' => 1]])
        ->and(app(SourceJournals::class)->counts('tests.other'))->toBe([]);
});

/**
 * SourceJournals::journals() of `tests.source` for $ids and $event, as days.
 *
 * @param  list<string>  $ids
 * @return array<string, string>
 */
function ctDates(array $ids, string $event): array
{
    return array_map(fn (JournalRef $journal): string => $journal->entryDate->toDateString(), app(SourceJournals::class)->journals('tests.source', $ids, $event));
}

it('gives the day each document of a source type was posted on, for one event, as a statement dates its rows', function (): void {
    booksOf(School::factory()->create());
    [$first, $second, $none] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    $charge = Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-15', sourceId: $first));
    Postings::post(Postings::charge((string) Str::uuid7(), 100, '2027-01-20', sourceId: $second));
    Postings::reverse($charge, '2027-01-25');

    expect(ctDates([$first, $second, $none], 'recorded'))->toEqualCanonicalizing([$first => '2027-01-15', $second => '2027-01-20'])
        ->and(ctDates([$first, $second], 'voided'))->toBe([$first => '2027-01-25'])
        ->and(ctDates([$second], 'recorded'))->toBe([$second => '2027-01-20'])
        ->and(ctDates([], 'recorded'))->toBe([])
        ->and(ctDates(['not-a-uuid'], 'recorded'))->toBe([]);
});

it('says whether a date is open and which is the earliest open date', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    [$january, $february] = booksOf($school);
    $periods = app(Periods::class);
    $date = fn (string $day): CarbonImmutable => CarbonImmutable::parse($day);

    expect($periods->isOpen($date('2027-01-31')))->toBeTrue()
        ->and($periods->isOpen($date('2026-12-31')))->toBeFalse()
        ->and($periods->earliestOpenDate()?->toDateString())->toBe('2027-01-01')
        ->and($periods->fiscalYearName($date('2027-12-31')))->toBe('2027')
        ->and(refusedWith(fn () => $periods->fiscalYearName($date('2028-01-01'))))->toBe('entry_date|ledger.period_closed')
        // A year's first and last day by its name (C14), none for a name the books do not have.
        ->and(array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $periods->fiscalYearRange('2027') ?? []))->toBe(['2027-01-01', '2027-12-31'])
        ->and($periods->fiscalYearRange('2028'))->toBeNull();

    app(ClosePeriod::class)->handle($january);
    expect($periods->isOpen($date('2027-01-31')))->toBeFalse()
        ->and($periods->isOpen($date('2027-02-01')))->toBeTrue()
        ->and($periods->earliestOpenDate()?->toDateString())->toBe('2027-02-01')
        // A closed month still names its year.
        ->and($periods->fiscalYearName($date('2027-01-15')))->toBe('2027');

    // lockOpen: the share lock an Action takes before numbering its own document.
    expect(fn () => $periods->lockOpen($date('2027-02-01')))->toThrow(NotInTransaction::class, 'Periods::lockOpen()');
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains($query->sql, 'for share')) {
            $locks[] = $query->bindings;
        }
    });
    expect(DB::transaction(fn (): string => $periods->lockOpen($date('2027-02-14'))))->toBe('2027')
        ->and($locks)->toHaveCount(1)
        ->and(refusedWith(fn () => DB::transaction(fn (): string => $periods->lockOpen($date('2027-01-14')))))->toBe('entry_date|ledger.period_closed')
        ->and(refusedWith(fn () => DB::transaction(fn (): string => $periods->lockOpen($date('2030-01-01')))))->toBe('entry_date|ledger.period_closed');

    app(ClosePeriod::class)->handle($february);
    expect($periods->earliestOpenDate()?->toDateString())->toBe('2027-03-01');
});

it('has no earliest open date with no books', function (): void {
    ActsInSchool::as(School::factory()->create());

    expect(app(Periods::class)->earliestOpenDate())->toBeNull()
        ->and(app(Periods::class)->isOpen(CarbonImmutable::parse('2027-01-01')))->toBeFalse();
});

it('locks a postable account for share for a module pointing at it', function (): void {
    $school = School::factory()->create();
    booksOf($school);
    ActsInSchool::accountant($school);
    $chart = app(ChartAccounts::class);
    $tuition = LedgerChart::account('4010')->id;

    expect(fn () => $chart->lockPostable($tuition))->toThrow(NotInTransaction::class, 'ChartAccounts::lockPostable()');

    $locks = 0;
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        $locks += str_contains($query->sql, 'from "ledger_accounts"') && str_contains($query->sql, 'for share') ? 1 : 0;
    });
    $locked = fn (string $id, ?AccountType $type = null): bool => DB::transaction(fn (): bool => $chart->lockPostable($id, $type === null ? null : AccountFilter::type($type)));

    expect($locked($tuition))->toBeTrue()
        ->and($locked($tuition, AccountType::Income))->toBeTrue()
        ->and($locked($tuition, AccountType::Expense))->toBeFalse()
        ->and($locked(LedgerChart::account('4000')->id))->toBeFalse()
        ->and($locked('not-an-id'))->toBeFalse()
        ->and($locks)->toBe(4);

    app(ArchiveAccount::class)->handle(LedgerChart::account('4060'));
    expect($locked(LedgerChart::account('4060')->id))->toBeFalse();
});

it('lets one account filter answer the picker, the check and the lock alike: any, a type, a purchase, a counter account (phase E review I5)', function (): void {
    $school = School::factory()->create();
    booksOf($school);
    ActsInSchool::accountant($school);
    $chart = app(ChartAccounts::class);
    $codes = fn (AccountFilter $filter): array => array_map(fn ($option): string => $option->code, $chart->postable($filter));
    $locks = fn (AccountFilter $filter): array => DB::transaction(fn (): array => array_values(array_filter(
        ['1010', '1100', '1200', '1510', '2000', '2200', '3000', '4010', '5010', '1000'],
        fn (string $code): bool => $chart->lockPostable(LedgerChart::account($code)->id, $filter),
    )));
    $checks = fn (AccountFilter $filter): array => array_values(array_filter(
        ['1010', '1100', '1200', '1510', '2000', '2200', '3000', '4010', '5010', '1000'],
        fn (string $code): bool => $chart->isPostable(LedgerChart::account($code)->id, $filter),
    ));

    // A purchase: every expense, and an asset that is neither money nor control; never income, a liability or equity.
    expect($locks(AccountFilter::purchase()))->toBe(['1510', '5010'])
        ->and($checks(AccountFilter::purchase()))->toBe(['1510', '5010'])
        ->and(array_values(array_intersect($codes(AccountFilter::purchase()), ['1010', '1100', '1200', '1510', '2200', '4010', '5010'])))->toBe(['1510', '5010'])
        // A counter account: any type, but neither money nor control (no group, as ever).
        ->and($locks(AccountFilter::counter()))->toBe(['1510', '2200', '3000', '4010', '5010'])
        ->and($checks(AccountFilter::counter()))->toBe(['1510', '2200', '3000', '4010', '5010'])
        ->and(array_values(array_intersect($codes(AccountFilter::counter()), ['1010', '1020', '1100', '1200', '2000', '2100', '2200', '3000', '4010'])))->toBe(['2200', '3000', '4010'])
        // Any live postable account, and one of a type.
        ->and($checks(AccountFilter::any()))->toBe(['1010', '1100', '1200', '1510', '2000', '2200', '3000', '4010', '5010'])
        ->and($checks(AccountFilter::type(AccountType::Liability)))->toBe(['2000', '2200'])
        ->and($chart->isPostable('not-an-id', AccountFilter::counter()))->toBeFalse();

    app(ArchiveAccount::class)->handle(LedgerChart::account('1510'));
    expect($checks(AccountFilter::purchase()))->toBe(['5010'])
        ->and($checks(AccountFilter::counter()))->toBe(['2200', '3000', '4010', '5010']);
});

it('holds a money account\'s balance lock only inside a transaction, and refuses an amount a day from then on would not hold (review I2)', function (): void {
    $school = School::factory()->create();
    booksOf($school);
    ActsInSchool::accountant($school);
    $accounts = app(MoneyAccounts::class);
    $float = LedgerChart::account('1020')->id;
    Postings::post(Postings::request([Postings::line('1020', Side::Debit, 100_000), Postings::line('1100', Side::Credit, 100_000)], '2027-01-05'));
    Postings::post(Postings::request([Postings::line('5120', Side::Debit, 70_000), Postings::line('1020', Side::Credit, 70_000)], '2027-01-20'));
    $refused = new FieldError('amount', 'tests.overdrawn');
    $holds = function (string $from, int $chhetrum) use ($accounts, $float, $refused): bool {
        try {
            $accounts->assertHolds($float, CarbonImmutable::parse($from), Money::chhetrum($chhetrum), $refused);

            return true;
        } catch (FieldError $e) {
            return $e === $refused ? false : throw $e;
        }
    };

    expect(fn () => $accounts->lockBalance($float))->toThrow(NotInTransaction::class, 'MoneyAccounts::lockBalance()')
        ->and(DB::transaction(function () use ($accounts, $float): bool {
            $accounts->lockBalance($float);

            return true;
        }))->toBeTrue()
        // From the 10th the float ends the 20th at Nu. 300: Nu. 300 holds, a chhetrum more does not.
        ->and($holds('2027-01-10', 30_000))->toBeTrue()
        ->and($holds('2027-01-10', 30_001))->toBeFalse()
        // From the 21st on it stands at Nu. 300 too; before the top-up, at nothing.
        ->and($holds('2027-01-21', 30_000))->toBeTrue()
        ->and($holds('2027-01-01', 1))->toBeFalse();
});
