<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * AccountTotals (C14): what an account moved over a range of days, from the posted lines: its net movement signed by
 * its normal side (debit for an asset or an expense, credit for the rest) and its debits.
 */

function atDay(string $day): CarbonImmutable
{
    return CarbonImmutable::parse($day);
}

/**
 * One account's debits, through the one read of AccountTotals (phase E review I5).
 *
 * @param  list<string>|null  $sourceTypes
 */
function debitsOf(AccountTotals $totals, string $accountId, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes = null): Money
{
    return $totals->debitsByAccount([$accountId], $from, $to, $sourceTypes)[$accountId] ?? Money::zero();
}

it('gives an account\'s net movement and debits for a range', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    booksOf($school);
    $student = (string) Str::uuid7();

    // 10 Jan: Nu. 14,000 tuition charged. 15 Jan: Nu. 10,000 received into the bank, Nu. 2,000 of salary paid from
    // it. 31 Jan: Nu. 3,000 received. 1 Feb: Nu. 500 of salary paid. A reversal of the 15 Jan receipt on 20 Jan.
    Postings::post(Postings::charge($student, 1_400_000, '2027-01-10'));
    $receipt = Postings::post(Postings::request([
        Postings::line('1100', Side::Debit, 1_000_000),
        Postings::line('fees.receivable', Side::Credit, 1_000_000, $student),
    ], '2027-01-15'));
    Postings::post(Postings::request([Postings::line('5010', Side::Debit, 200_000), Postings::line('1100', Side::Credit, 200_000)], '2027-01-15'));
    Postings::post(Postings::request([
        Postings::line('1100', Side::Debit, 300_000),
        Postings::line('fees.receivable', Side::Credit, 300_000, $student),
    ], '2027-01-31'));
    Postings::post(Postings::request([Postings::line('5010', Side::Debit, 50_000), Postings::line('1100', Side::Credit, 50_000)], '2027-02-01'));
    Postings::reverse($receipt, '2027-01-20');

    $totals = app(AccountTotals::class);
    $bank = LedgerChart::account('1100')->id;
    $january = [atDay('2027-01-01'), atDay('2027-01-31')];

    // The bank (an asset): debits 10,000 + 3,000 in January, the reversal a credit; net 13,000 − 2,000 − 10,000.
    expect(debitsOf($totals, $bank, ...$january)->format())->toBe('Nu. 13,000.00')
        ->and($totals->net($bank, ...$january)->format())->toBe('Nu. 1,000.00')
        // Both ends are in the range: the 15th alone, and the 31st alone.
        ->and(debitsOf($totals, $bank, atDay('2027-01-15'), atDay('2027-01-15'))->format())->toBe('Nu. 10,000.00')
        ->and($totals->net($bank, atDay('2027-01-31'), atDay('2027-01-31'))->format())->toBe('Nu. 3,000.00')
        // February: only the salary paid from it, a credit: the net is negative, shown as it is.
        ->and($totals->net($bank, atDay('2027-02-01'), atDay('2027-02-28'))->format())->toBe('-Nu. 500.00')
        ->and(debitsOf($totals, $bank, atDay('2027-02-01'), atDay('2027-02-28'))->isZero())->toBeTrue();

    // Tuition (income): credit-normal, so the charge is +14,000. Salaries (an expense): debit-normal, +2,000.
    expect($totals->net(LedgerChart::account('4010')->id, ...$january)->format())->toBe('Nu. 14,000.00')
        ->and(debitsOf($totals, LedgerChart::account('4010')->id, ...$january)->isZero())->toBeTrue()
        ->and($totals->net(LedgerChart::account('5010')->id, ...$january)->format())->toBe('Nu. 2,000.00')
        ->and($totals->net(LedgerChart::account('5010')->id, atDay('2027-01-01'), atDay('2027-02-28'))->format())->toBe('Nu. 2,500.00')
        // Fees received in advance (a liability) with no lines, and receivable (an asset) for the month.
        ->and($totals->net(LedgerChart::account('2100')->id, ...$january)->isZero())->toBeTrue()
        ->and($totals->net(LedgerChart::account('1200')->id, ...$january)->format())->toBe('Nu. 11,000.00')
        // Before the books' lines and after them: nothing.
        ->and($totals->net($bank, atDay('2026-12-01'), atDay('2026-12-31'))->isZero())->toBeTrue();
});

it('gives an account\'s balance as of the end of a day, or of everything posted (E4, M7)', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    booksOf($school);
    $student = (string) Str::uuid7();
    Postings::post(Postings::request([Postings::line('1020', Side::Debit, 1_000_000), Postings::line('1100', Side::Credit, 1_000_000)], '2027-01-05'));
    Postings::post(Postings::request([Postings::line('5120', Side::Debit, 85_000), Postings::line('1020', Side::Credit, 85_000)], '2027-01-10'));
    $late = Postings::post(Postings::request([Postings::line('5120', Side::Debit, 20_000), Postings::line('1020', Side::Credit, 20_000)], '2027-02-03'));
    Postings::reverse($late, '2027-02-04');
    Postings::post(Postings::charge($student, 1_400_000, '2027-01-10'));
    $totals = app(AccountTotals::class);
    $float = LedgerChart::account('1020')->id;

    // An asset: debits less credits, to the end of the day asked (its own lines included), or everything.
    expect($totals->balance($float, atDay('2027-01-04'))->isZero())->toBeTrue()
        ->and($totals->balance($float, atDay('2027-01-05'))->format())->toBe('Nu. 10,000.00')
        ->and($totals->balance($float, atDay('2027-01-10'))->format())->toBe('Nu. 9,150.00')
        ->and($totals->balance($float, atDay('2027-02-03'))->format())->toBe('Nu. 8,950.00')
        ->and($totals->balance($float)->format())->toBe('Nu. 9,150.00')
        // The bank (an asset) below nothing is shown as it is; tuition (income) is credit-normal.
        ->and($totals->balance(LedgerChart::account('1100')->id)->format())->toBe('-Nu. 10,000.00')
        ->and($totals->balance(LedgerChart::account('4010')->id)->format())->toBe('Nu. 14,000.00')
        ->and($totals->balance('not-an-id')->isZero())->toBeTrue()
        ->and(fn () => $totals->balance((string) Str::uuid7()))->toThrow(LogicException::class);
});

it('gives an account\'s movement day by day from a day on, and the lowest balance at the end of any of those days (E4 fix I1)', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    booksOf($school);
    // The float: Nu. 1,000 on 2 Jan, Nu. 800 spent on 3 Jan (two lines that day), Nu. 5,000 on 14 Jan.
    Postings::post(Postings::request([Postings::line('1020', Side::Debit, 100_000), Postings::line('1100', Side::Credit, 100_000)], '2027-01-02'));
    Postings::post(Postings::request([Postings::line('5120', Side::Debit, 50_000), Postings::line('1020', Side::Credit, 50_000)], '2027-01-03'));
    Postings::post(Postings::request([Postings::line('5120', Side::Debit, 30_000), Postings::line('1020', Side::Credit, 30_000)], '2027-01-03'));
    Postings::post(Postings::request([Postings::line('1020', Side::Debit, 500_000), Postings::line('1100', Side::Credit, 500_000)], '2027-01-14'));
    $totals = app(AccountTotals::class);
    $float = LedgerChart::account('1020')->id;

    $all = $totals->dailyMovements($float, atDay('2027-01-01'));
    expect($all->before->isZero())->toBeTrue()
        ->and(array_map(fn ($net) => $net->format(), $all->days))->toBe(['2027-01-02' => 'Nu. 1,000.00', '2027-01-03' => '-Nu. 800.00', '2027-01-14' => 'Nu. 5,000.00'])
        ->and($all->closing()->format())->toBe('Nu. 5,200.00')
        // 1 Jan itself ends at nothing; the lowest after is 200 on 3 Jan.
        ->and($all->lowest()->isZero())->toBeTrue()
        ->and($totals->dailyMovements($float, atDay('2027-01-02'))->lowest()->format())->toBe('Nu. 200.00')
        // From 4 Jan (no lines that day): the day before ended at 200, and so did the 4th.
        ->and($totals->dailyMovements($float, atDay('2027-01-04'))->before->format())->toBe('Nu. 200.00')
        ->and($totals->dailyMovements($float, atDay('2027-01-04'))->lowest()->format())->toBe('Nu. 200.00')
        // From 14 Jan: only the top-up day.
        ->and($totals->dailyMovements($float, atDay('2027-01-14'))->lowest()->format())->toBe('Nu. 5,200.00')
        // An upper bound leaves later days out.
        ->and(array_keys($totals->dailyMovements($float, atDay('2027-01-01'), atDay('2027-01-13'))->days))->toBe(['2027-01-02', '2027-01-03'])
        ->and($totals->dailyMovements('not-an-id', atDay('2027-01-01'))->days)->toBe([])
        ->and(fn () => $totals->dailyMovements((string) Str::uuid7(), atDay('2027-01-01')))->toThrow(LogicException::class);
});

it('refuses an account that is not this school\'s, and gives nothing for no account id', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    booksOf($school);
    $other = LedgerChart::account('1100')->id;
    $totals = app(AccountTotals::class);

    expect($totals->net('not-an-id', atDay('2027-01-01'), atDay('2027-01-31'))->isZero())->toBeTrue()
        ->and(debitsOf($totals, 'not-an-id', atDay('2027-01-01'), atDay('2027-01-31'))->isZero())->toBeTrue()
        ->and(fn () => $totals->net((string) Str::uuid7(), atDay('2027-01-01'), atDay('2027-01-31')))->toThrow(LogicException::class);

    $second = School::factory()->create();
    ActsInSchool::signedIn($second, ActsInSchool::userWithRole($second, Role::Accountant));
    booksOf($second);
    expect(fn () => app(AccountTotals::class)->net($other, atDay('2027-01-01'), atDay('2027-01-31')))->toThrow(LogicException::class);
});

it('gives the debits of chosen source types only, and names any account, archived or not (C14 review I2, M7)', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    booksOf($school);
    $student = (string) Str::uuid7();
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 1_000_000), Postings::line('fees.receivable', Side::Credit, 1_000_000, $student)], '2027-01-15'));
    $totals = app(AccountTotals::class);
    $bank = LedgerChart::account('1100')->id;
    $january = [atDay('2027-01-01'), atDay('2027-01-31')];

    expect(debitsOf($totals, $bank, ...[...$january, ['tests.source']])->format())->toBe('Nu. 10,000.00')
        ->and(debitsOf($totals, $bank, ...[...$january, ['fees.payment']])->isZero())->toBeTrue()
        ->and(debitsOf($totals, $bank, ...[...$january, []])->isZero())->toBeTrue()
        ->and(debitsOf($totals, 'not-an-id', ...[...$january, ['tests.source']])->isZero())->toBeTrue();

    app(ArchiveAccount::class)->handle(LedgerChart::account('1020'));
    expect(app(ChartAccounts::class)->labels([$bank, LedgerChart::account('1020')->id, LedgerChart::account('5010')->id, 'not-an-id', (string) Str::uuid7()]))->toBe([
        LedgerChart::account('1020')->id => '1020 '.LedgerChart::account('1020')->name,
        $bank => '1100 '.LedgerChart::account('1100')->name,
        LedgerChart::account('5010')->id => '5010 Salaries',
    ]);
});
