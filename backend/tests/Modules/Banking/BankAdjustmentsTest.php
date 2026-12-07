<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\RecordBankAdjustment;
use App\Modules\Banking\Actions\VoidBankAdjustment;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\LedgerChart;

/*
 * Bank adjustments (design 3.10, 4.4 P16 and P17; plan F1): what the bank did on its own and the statement shows, a
 * charge it took (money out) or interest it paid (money in). The other side is Bank charges or Bank interest earned by
 * default (the mappings `banking.charges` and `banking.interest`), or an account the accountant chose that is neither a
 * money account nor a control account. A void reverses it.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('a bank charge defaults to the bank charges account and interest to bank interest', function (): void {
    Banking::books();

    $charge = Banking::adjustment(AdjustmentDirection::MoneyOut, 150, on: '2026-11-14');
    $interest = Banking::adjustment(AdjustmentDirection::MoneyIn, 1_200, description: 'Interest for October');

    expect($charge->counter_account_id)->toBe(LedgerChart::account('5460')->id)
        ->and($interest->counter_account_id)->toBe(LedgerChart::account('4210')->id)
        ->and($charge->entry_date->toDateString())->toBe('2026-11-14')
        ->and(Banking::balance('5460')->format())->toBe('Nu. 150.00')
        ->and(Banking::balance('4210')->format())->toBe('Nu. 1,200.00')
        ->and(Banking::balance('1100')->format())->toBe('Nu. 1,050.00')
        ->and(AuditEvent::query()->where('action', 'banking.adjustment.recorded')->count())->toBe(2);
});

it('takes a counter account the accountant chose, never a money account or a control account', function (): void {
    Banking::books();

    $other = Banking::adjustment(AdjustmentDirection::MoneyOut, 90, '5490');
    expect($other->counter_account_id)->toBe(LedgerChart::account('5490')->id)
        ->and(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyOut, 90, '1010')))->toBe('counter_account|banking.adjustment.counter_invalid')
        ->and(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyIn, 90, '1200')))->toBe('counter_account|banking.adjustment.counter_invalid')
        ->and(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyIn, 90, '4200')))->toBe('counter_account|banking.adjustment.counter_invalid');
});

it('is made on a bank only, on a day of an open month', function (): void {
    Banking::books();
    $on = fn (string $code): ?string => refusedWith(fn () => app(RecordBankAdjustment::class)->handle(
        (string) Str::uuid7(), LedgerChart::account($code)->id, Carbon::parse('2026-11-15')->toImmutable(), AdjustmentDirection::MoneyOut, null, Money::ngultrum(10), 'Charge'));

    expect($on('1010'))->toBe('bank_account|banking.adjustment.bank_kind')
        ->and($on('5460'))->toBe('bank_account|banking.adjustment.bank_invalid')
        ->and(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyOut, 10, on: '2026-11-16')))->toBe('adjusted_on|banking.adjustment.date_future')
        ->and(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyOut, 10, description: '')))->toBe('description|banking.adjustment.description_required')
        ->and(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyOut, 0)))->toBe('amount|banking.adjustment.amount_required');

    expect(BankAdjustment::query()->count())->toBe(0);
});

it('an adjustment dated in a closed month is refused with the offer, and with post on today is posted today', function (): void {
    [$school] = Banking::books();
    Carbon::setTestNow('2026-12-02 10:00:00');
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    // Found at reconciliation after the month closed: refused, then posted on today's date, keeping the bank's date.
    expect(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyOut, 10, on: '2026-11-30')))->toBe('adjusted_on|banking.adjustment.period_closed')
        ->and(__('banking.adjustment.period_closed'))->toContain("today's date")
        ->and(BankAdjustment::query()->count())->toBe(0);

    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyOut, 10, on: '2026-11-30', postToday: true);
    expect($adjustment->adjusted_on->toDateString())->toBe('2026-11-30')
        ->and($adjustment->entry_date->toDateString())->toBe('2026-12-02')
        ->and(Journal::query()->where('source_type', 'banking.adjustment')->where('source_id', $adjustment->id)->sole()->entry_date->toDateString())->toBe('2026-12-02');

    // An open month's day is posted on its own date, asked or not.
    expect(Banking::adjustment(AdjustmentDirection::MoneyIn, 20, on: '2026-12-01', postToday: true)->entry_date->toDateString())->toBe('2026-12-01');

    // Voided later, the one posted on today is reversed on the day it was posted, its month still open (F1 re-review m4).
    Carbon::setTestNow('2026-12-04 10:00:00');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(VoidBankAdjustment::class)->handle($adjustment, 'Charged in error');
    expect(Journal::query()->where('source_type', 'banking.adjustment')->where('source_id', $adjustment->id)->where('source_event', 'voided')->sole()->entry_date->toDateString())->toBe('2026-12-02');
});

it('a double submit records one adjustment, and a void reverses it', function (): void {
    Banking::books();
    $id = (string) Str::uuid7();

    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyOut, 150, id: $id);
    expect(Banking::adjustment(AdjustmentDirection::MoneyOut, 150, id: $id)->id)->toBe($adjustment->id)
        ->and(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyIn, 150, id: $id)))->toBe('form|banking.adjustment.changed');

    app(VoidBankAdjustment::class)->handle($adjustment, 'The bank refunded the charge');

    expect(Journal::query()->where('source_type', 'banking.adjustment')->where('source_id', $adjustment->id)->where('source_event', 'voided')->count())->toBe(1)
        ->and(Banking::balance('5460')->isZero())->toBeTrue()
        ->and(Banking::balance('1100')->isZero())->toBeTrue()
        ->and(refusedWith(fn () => app(VoidBankAdjustment::class)->handle($adjustment, 'Again')))->toBe('adjustment|banking.adjustment.void.already_voided')
        ->and(refusedWith(fn () => Banking::adjustment(AdjustmentDirection::MoneyOut, 150, id: $id)))->toBe('form|banking.adjustment.id_voided');
});

it('a voided adjustment reads its voider once, however often its note is asked (F1 re-review m6)', function (): void {
    Banking::books();
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyOut, 150);
    app(VoidBankAdjustment::class)->handle($adjustment, 'The bank refunded the charge');
    $voided = BankAdjustment::query()->findOrFail($adjustment->id);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $first = $voided->voidedNote(app(SchoolClock::class));
    $second = $voided->voidedNote(app(SchoolClock::class));
    DB::disableQueryLog();

    expect($first)->toBe($second)->toContain('The bank refunded the charge')
        ->and(count(DB::getQueryLog()))->toBe(1);
});

it('a recorded adjustment cannot be changed', function (): void {
    Banking::books();
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyIn, 1_200);

    expectViolation(fn () => DB::table('bank_adjustments')->where('id', $adjustment->id)->update(['direction' => 'money_out']), 'bank_adjustments_freeze');
    expect(fn () => DB::transaction(fn () => DB::table('bank_adjustments')->where('id', $adjustment->id)->delete()))->toThrow(QueryException::class);
});
