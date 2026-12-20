<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payables\Actions\RecordCashCount;
use App\Modules\Payables\Actions\RecordPettyCashVoucher;
use App\Modules\Payables\Actions\VoidPettyCashVoucher;
use App\Modules\Payables\Ledger\PayablesCloseChecks;
use App\Modules\Payables\Models\CashCount;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\Queries\PettyCashBookRow;
use App\Modules\Payables\Queries\PettyCashReads;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\Periods;
use Tests\Support\PettyCash;
use Tests\Support\Postings;

/*
 * Petty cash (design 3.9, 4.4 P14; plan E4, M6, M7; D41, D28, D20): a voucher spends from the float account, at most the
 * school's voucher limit (anything larger is a bill) and never more than the float holds. P14 posts it; it is numbered
 * PC- per financial year; a void reverses it and puts the money back. The running balance is the float's ledger balance,
 * nothing stored. A cash count at the month's end is checked against the ledger by the month close (a warning).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The petty cash item of the close checklist for $month. */
function pettyCashCheck(string $month): CloseCheckResult
{
    $results = array_values(array_filter(app(PayablesCloseChecks::class)->forMonth(CarbonImmutable::parse($month)), fn (CloseCheckResult $result): bool => $result->name === 'payables.petty_cash_counted'));

    return $results[0] ?? throw new LogicException('No petty cash close check.');
}

it('a voucher over the limit is refused', function (): void {
    Bills::books();
    PettyCash::fund(10_000);

    // D41: at most Nu. 2,000 a voucher; anything larger is entered as a bill.
    expect(refusedWith(fn () => PettyCash::spend(Money::chhetrum(2_000_01))))->toBe('amount|payables.petty_cash.over_limit')
        ->and(__('payables.petty_cash.over_limit'))->toContain('enter it as a bill')
        ->and(PettyCashVoucher::query()->count())->toBe(0);

    $voucher = PettyCash::spend(2_000);
    expect($voucher->voucher_no)->toBe('PC-2026-000001')
        ->and($voucher->amount->format())->toBe('Nu. 2,000.00');
});

it('records a voucher with its receipt, posts P14 and audits it', function (): void {
    Bills::books();
    PettyCash::fund(10_000);

    $voucher = PettyCash::spend(850, '2026-11-14', receipt: PettyCash::receipt());

    $journal = Journal::query()->where('source_type', 'payables.petty_cash_voucher')->where('source_id', $voucher->id)->where('source_event', 'recorded')->sole();
    expect($voucher->spent_on->toDateString())->toBe('2026-11-14')
        ->and($voucher->entry_date->toDateString())->toBe('2026-11-14')
        ->and($voucher->payee)->toBe('Norbu Traders')
        ->and($voucher->receipt_file_id)->not->toBeNull()
        ->and($journal->entry_date->toDateString())->toBe('2026-11-14')
        ->and(PettyCash::balance()->format())->toBe('Nu. 9,150.00')
        ->and(app(AccountTotals::class)->balance(LedgerChart::account('5120')->id)->format())->toBe('Nu. 850.00')
        ->and(AuditEvent::query()->where('action', 'payables.petty_cash.recorded')->count())->toBe(1);
});

it('refuses a voucher from no float, to an account a bill may not be charged to, or on a day it cannot be', function (): void {
    Bills::books();
    PettyCash::fund(10_000);
    $spend = fn (?string $id = null, ?string $account = null, string $on = '2026-11-14', string $payee = 'Norbu Traders', string $description = 'Printer paper', ?string $expense = null, ?Money $amount = null): PettyCashVoucher => app(RecordPettyCashVoucher::class)->handle(
        $id ?? (string) Str::uuid7(),
        $account ?? PettyCash::account(),
        CarbonImmutable::parse($on),
        $payee,
        $description,
        $expense ?? LedgerChart::account('5120')->id,
        $amount ?? Money::ngultrum(100),
        null,
    );

    expect(refusedWith(fn () => $spend(account: LedgerChart::account('1100')->id)))->toBe('petty_cash_account_id|payables.petty_cash.account_kind')
        ->and(refusedWith(fn () => $spend(account: LedgerChart::account('5120')->id)))->toBe('petty_cash_account_id|payables.petty_cash.account_invalid')
        ->and(refusedWith(fn () => $spend(expense: LedgerChart::account('4010')->id)))->toBe('expense_account_id|payables.petty_cash.expense_invalid')
        ->and(refusedWith(fn () => $spend(expense: LedgerChart::account('1020')->id)))->toBe('expense_account_id|payables.petty_cash.expense_invalid')
        ->and(refusedWith(fn () => $spend(payee: '  ')))->toBe('payee|payables.petty_cash.payee_required')
        ->and(refusedWith(fn () => $spend(description: '')))->toBe('description|payables.petty_cash.description_required')
        ->and(refusedWith(fn () => $spend(amount: Money::zero())))->toBe('amount|payables.petty_cash.amount_required')
        ->and(refusedWith(fn () => $spend(on: '2026-11-16')))->toBe('spent_on|payables.petty_cash.date_future')
        ->and(refusedWith(fn () => $spend(on: '2026-10-31')))->toBe('spent_on|payables.petty_cash.before_switch_over')
        ->and(refusedWith(fn () => $spend(id: 'not-an-id')))->toBe('form|payables.petty_cash.id_invalid')
        ->and(PettyCashVoucher::query()->count())->toBe(0);
});

it('a voucher dated in a closed month is refused, or posted on today when asked', function (): void {
    Bills::books();
    PettyCash::fund(10_000);
    Carbon::setTestNow('2026-12-10 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    expect(refusedWith(fn () => PettyCash::spend(300, '2026-11-28')))->toBe('spent_on|payables.petty_cash.period_closed');
    $voucher = PettyCash::spend(300, '2026-11-28', postToday: true);
    expect($voucher->spent_on->toDateString())->toBe('2026-11-28')
        ->and($voucher->entry_date->toDateString())->toBe('2026-12-10');
});

it('the running balance is the ledger balance', function (): void {
    [$school] = Bills::books();
    PettyCash::fund(10_000, '2026-11-02');
    $stamps = PettyCash::spend(850, '2026-11-05', payee: 'Post office', description: 'Stamps');
    // A top-up that is no voucher (a journal on the float) comes in between.
    PettyCash::fund(3_000, '2026-11-08');
    $taxi = PettyCash::spend(1_200, '2026-11-10', payee: 'Taxi', description: 'Fare to the dzongkhag office');
    $tea = PettyCash::spend(500, '2026-11-12', payee: 'Canteen', description: 'Tea for visitors');
    app(VoidPettyCashVoucher::class)->handle($tea, 'Paid twice');
    $bulbs = PettyCash::spend(400, '2026-11-14', payee: 'Hardware shop', description: 'Bulbs');

    $book = app(PettyCashReads::class)->book(PettyCash::account(), CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-15'));
    $rows = array_map(fn (PettyCashBookRow $row): array => [$row->kind->value, $row->date->toDateString(), $row->voucher?->voucher_no, $row->change->format(), $row->balance->format()], $book['rows']);

    expect($book['opening']->format())->toBe('Nu. 0.00')
        ->and($rows)->toBe([
            ['other', '2026-11-02', null, 'Nu. 10,000.00', 'Nu. 10,000.00'],
            ['voucher', '2026-11-05', $stamps->voucher_no, '-Nu. 850.00', 'Nu. 9,150.00'],
            ['other', '2026-11-08', null, 'Nu. 3,000.00', 'Nu. 12,150.00'],
            ['voucher', '2026-11-10', $taxi->voucher_no, '-Nu. 1,200.00', 'Nu. 10,950.00'],
            ['voucher', '2026-11-12', $tea->voucher_no, '-Nu. 500.00', 'Nu. 10,450.00'],
            ['void', '2026-11-12', $tea->voucher_no, 'Nu. 500.00', 'Nu. 10,950.00'],
            ['voucher', '2026-11-14', $bulbs->voucher_no, '-Nu. 400.00', 'Nu. 10,550.00'],
        ])
        ->and($book['closing']->format())->toBe('Nu. 10,550.00')
        ->and(PettyCash::balance()->format())->toBe('Nu. 10,550.00');

    // A void after the month closed lands on today: December's book starts where November's ended and gets it back.
    Carbon::setTestNow('2026-12-10 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    Bills::principal($school);
    app(VoidPettyCashVoucher::class)->handle($bulbs, 'Returned to the shop');
    $december = app(PettyCashReads::class)->book(PettyCash::account(), CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-10'));
    expect($december['opening']->format())->toBe('Nu. 10,550.00')
        ->and(array_map(fn (PettyCashBookRow $row): array => [$row->kind->value, $row->date->toDateString(), $row->balance->format()], $december['rows']))->toBe([['void', '2026-12-10', 'Nu. 10,950.00']])
        ->and($december['closing']->format())->toBe(PettyCash::balance()->format());
});

it('a voucher cannot overdraw the float', function (): void {
    Bills::books();
    PettyCash::fund(1_000, '2026-11-02');

    expect(refusedWith(fn () => PettyCash::spend(1_500)))->toBe('amount|payables.petty_cash.overdrawn');
    PettyCash::spend(800, '2026-11-03');
    expect(refusedWith(fn () => PettyCash::spend(201)))->toBe('amount|payables.petty_cash.overdrawn');

    // Topped up since: today it holds Nu. 5,200, but on 4 November it held Nu. 200, and the books may not show the float
    // below nothing on any day a voucher is entered.
    PettyCash::fund(5_000, '2026-11-14');
    expect(refusedWith(fn () => PettyCash::spend(500, '2026-11-04')))->toBe('amount|payables.petty_cash.overdrawn')
        // The refusal states what the float can give (full test fix round, the builder's "not done").
        ->and(refusalMessage(fn () => PettyCash::spend(500, '2026-11-04')))->toBe(__('payables.petty_cash.overdrawn', ['available' => 'Nu. 200.00']))->toContain('Nu. 200.00')
        ->and(PettyCash::spend(200, '2026-11-04')->amount->format())->toBe('Nu. 200.00')
        ->and(PettyCash::spend(5_000 - 3_000, '2026-11-15')->amount->format())->toBe('Nu. 2,000.00')
        ->and(PettyCash::balance()->format())->toBe('Nu. 3,000.00')
        ->and(PettyCashVoucher::query()->count())->toBe(3);
});

it('a voucher dated back cannot take the float below nothing on any day since', function (): void {
    Bills::books();
    // The review's example (E4 fix I1): Nu. 1,000 on 2 November, Nu. 800 spent on the 3rd, Nu. 5,000 topped up on the
    // 14th. The float holds Nu. 5,200 now and held Nu. 1,000 on the 2nd, but a voucher of Nu. 500 dated the 2nd would
    // leave it at -Nu. 300 from the 3rd to the 13th.
    PettyCash::fund(1_000, '2026-11-02');
    PettyCash::spend(800, '2026-11-03');
    PettyCash::fund(5_000, '2026-11-14');

    expect(refusedWith(fn () => PettyCash::spend(500, '2026-11-02')))->toBe('amount|payables.petty_cash.overdrawn')
        ->and(refusedWith(fn () => PettyCash::spend(201, '2026-11-02')))->toBe('amount|payables.petty_cash.overdrawn')
        // Nu. 200 dated the 2nd leaves nothing on the 3rd to the 13th, never below.
        ->and(PettyCash::spend(200, '2026-11-02')->amount->format())->toBe('Nu. 200.00')
        // Dated after the top-up, the whole Nu. 5,000 may go.
        ->and(PettyCash::spend(2_000, '2026-11-14')->amount->format())->toBe('Nu. 2,000.00');

    // No day of the float's book ends below nothing.
    $lowest = array_map(fn (PettyCashBookRow $row): int => $row->balance->compare(Money::zero()),
        app(PettyCashReads::class)->book(PettyCash::account(), CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-15'))['rows']);
    expect($lowest)->not->toContain(-1);
});

it('a double submit records one voucher', function (): void {
    Bills::books();
    // More than half the float: a replay checked after the balance would be refused as overdrawn.
    PettyCash::fund(1_500);
    $id = (string) Str::uuid7();

    $first = PettyCash::spend(1_000, '2026-11-14', $id, receipt: PettyCash::receipt());
    $again = PettyCash::spend(1_000, '2026-11-14', $id, receipt: PettyCash::receipt());

    expect($again->id)->toBe($first->id)
        ->and($again->receipt_file_id)->toBe($first->receipt_file_id)
        ->and(PettyCashVoucher::query()->count())->toBe(1)
        ->and(StoredFile::query()->count())->toBe(1)
        ->and(Journal::query()->where('source_type', 'payables.petty_cash_voucher')->count())->toBe(1)
        ->and(PettyCash::balance()->format())->toBe('Nu. 500.00')
        // The same id with other details is refused.
        ->and(refusedWith(fn () => PettyCash::spend(100, '2026-11-14', $id)))->toBe('form|payables.petty_cash.changed');

    // Voided since, the form's id is never "recorded" again.
    app(VoidPettyCashVoucher::class)->handle($first, 'Typed wrong');
    expect(refusedWith(fn () => PettyCash::spend(1_000, '2026-11-14', $id)))->toBe('form|payables.petty_cash.id_voided');
});

it('voiding a voucher puts the money back', function (): void {
    [$school] = Bills::books();
    PettyCash::fund(2_000);
    $voucher = PettyCash::spend(1_800, '2026-11-14');
    expect(PettyCash::balance()->format())->toBe('Nu. 200.00')
        ->and(refusedWith(fn () => app(VoidPettyCashVoucher::class)->handle($voucher, ' ')))->toBe('reason|payables.petty_cash.void.reason_required')
        ->and(app(VoidPettyCashVoucher::class)->allows($voucher))->toBeTrue();

    // The next school day (D20): the accountant no longer may; the principal may.
    Carbon::setTestNow('2026-11-16 09:00:00');
    expect(app(VoidPettyCashVoucher::class)->allows($voucher))->toBeFalse()
        ->and(fn () => app(VoidPettyCashVoucher::class)->handle($voucher, 'Typed wrong'))->toThrow(AuthorizationException::class);
    Bills::principal($school);
    $voided = app(VoidPettyCashVoucher::class)->handle($voucher, 'Bought twice');

    expect($voided->voided_at)->not->toBeNull()
        ->and($voided->void_reason)->toBe('Bought twice')
        ->and($voided->voucher_no)->toBe('PC-2026-000001')
        ->and(PettyCash::balance()->format())->toBe('Nu. 2,000.00')
        // The month is open: the reversal is dated the voucher's own day.
        ->and(Journal::query()->where('source_id', $voucher->id)->where('source_event', 'voided')->sole()->entry_date->toDateString())->toBe('2026-11-14')
        ->and(AuditEvent::query()->where('action', 'payables.petty_cash.voided')->count())->toBe(1)
        ->and(refusedWith(fn () => app(VoidPettyCashVoucher::class)->handle($voucher, 'Again')))->toBe('voucher|payables.petty_cash.void.already_voided');
});

it('a count that differs from the ledger warns at the month close', function (): void {
    Bills::books();
    PettyCash::fund(10_000, '2026-11-02');
    PettyCash::spend(850, '2026-11-14');
    Carbon::setTestNow('2026-12-01 09:00:00');

    // No count on the month's last day yet.
    expect(pettyCashCheck('2026-11-01')->passed)->toBeFalse()
        ->and(pettyCashCheck('2026-11-01')->blocks)->toBeFalse();

    // Counted on 30 November: Nu. 9,150 in the box, as the ledger holds.
    $count = app(RecordCashCount::class)->handle(PettyCash::account(), CarbonImmutable::parse('2026-11-30'), Money::ngultrum(9_150), null);
    expect($count->ledger_amount->format())->toBe('Nu. 9,150.00')
        ->and(pettyCashCheck('2026-11-01')->passed)->toBeTrue();

    // A recount the same day is a new row, and the latest stands: Nu. 50 short.
    Carbon::setTestNow('2026-12-01 09:05:00');
    app(RecordCashCount::class)->handle(PettyCash::account(), CarbonImmutable::parse('2026-11-30'), Money::ngultrum(9_100), 'Counted again');
    $check = pettyCashCheck('2026-11-01');
    expect(CashCount::query()->count())->toBe(2)
        ->and($check->passed)->toBeFalse()
        ->and($check->blocks)->toBeFalse()
        ->and($check->message)->toContain('Petty cash');

    // Counted right again; then a voucher dated in November is entered after the count: the ledger moved, the check
    // works the balance out when it runs, and warns.
    Carbon::setTestNow('2026-12-01 09:10:00');
    app(RecordCashCount::class)->handle(PettyCash::account(), CarbonImmutable::parse('2026-11-30'), Money::ngultrum(9_150), null);
    expect(pettyCashCheck('2026-11-01')->passed)->toBeTrue();
    PettyCash::spend(150, '2026-11-29');
    expect(pettyCashCheck('2026-11-01')->passed)->toBeFalse();
});

it('passes the month close for a petty cash account that was never used', function (): void {
    Bills::books();
    Carbon::setTestNow('2026-12-01 09:00:00');

    // The chart's 1020 has no entry at all: nothing to count, no warning.
    expect(pettyCashCheck('2026-11-01')->passed)->toBeTrue();

    // Used once, even back to nothing since, it is counted.
    PettyCash::fund(100, '2026-11-02');
    PettyCash::spend(100, '2026-11-03');
    expect(PettyCash::balance()->isZero())->toBeTrue()
        ->and(pettyCashCheck('2026-11-01')->passed)->toBeFalse();
});

it('passes the month close for a float first used after that month (E4 re-review N5)', function (): void {
    Bills::books();
    Carbon::setTestNow('2026-12-05 09:00:00');

    // Books from 1 November; the float is first funded in December, so November has nothing to count.
    PettyCash::fund(500, '2026-12-02');
    expect(pettyCashCheck('2026-11-01')->passed)->toBeTrue()
        ->and(pettyCashCheck('2026-12-01')->passed)->toBeFalse();
});

it('counts against a ledger below nothing', function (): void {
    Bills::books();
    // Cash on hand (1010) paid out more than it took in: the books hold -Nu. 300 there.
    Postings::post(Postings::request([Postings::line('5120', Side::Debit, 30_000), Postings::line('1010', Side::Credit, 30_000)], '2026-11-10'));

    $count = app(RecordCashCount::class)->handle(LedgerChart::account('1010')->id, CarbonImmutable::parse('2026-11-15'), Money::zero(), 'The box is empty');

    expect($count->ledger_amount->format())->toBe('Nu. 300.00')
        ->and($count->ledger_below_nothing)->toBeTrue()
        ->and($count->counted_amount->isZero())->toBeTrue();
});

it('refuses a count of no cash account, of a day to come, or below nothing', function (): void {
    Bills::books();
    PettyCash::fund(1_000);
    $count = fn (string $account, string $on = '2026-11-15', int $chhetrum = 100_00) => app(RecordCashCount::class)->handle($account, CarbonImmutable::parse($on), Money::chhetrum($chhetrum), null);

    expect(refusedWith(fn () => $count(LedgerChart::account('1100')->id)))->toBe('money_account_id|payables.cash_count.account_kind')
        ->and(refusedWith(fn () => $count(LedgerChart::account('5120')->id)))->toBe('money_account_id|payables.cash_count.account_invalid')
        ->and(refusedWith(fn () => $count(PettyCash::account(), '2026-11-16')))->toBe('counted_on|payables.cash_count.date_future')
        ->and(refusedWith(fn () => $count(PettyCash::account(), chhetrum: -1)))->toBe('counted_amount|payables.cash_count.amount_negative')
        ->and(CashCount::query()->count())->toBe(0);

    // Cash on hand is counted too; a count posts nothing.
    $cash = $count(LedgerChart::account('1010')->id);
    expect($cash->ledger_amount->isZero())->toBeTrue()
        ->and(Journal::query()->where('source_type', 'like', 'payables.%')->count())->toBe(0)
        // The same account and day counted twice within one second is refused, never a server error.
        ->and(refusedWith(fn () => $count(LedgerChart::account('1010')->id)))->toBe('counted_amount|payables.cash_count.too_soon');
});
