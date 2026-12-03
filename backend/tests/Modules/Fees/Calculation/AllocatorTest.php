<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\AllocationResult;
use App\Modules\Fees\Calculation\Allocator;
use App\Modules\Fees\Calculation\BankRefKey;
use App\Modules\Fees\Calculation\HeldAdvance;
use App\Modules\Fees\Calculation\OpenCharge;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// Which charges a payment settles (design 3.8, D15, D16), pure: worked examples on the template's Nu. 14,000 a month.

/** An open charge $id due on $due, of a head at $position, with $ngultrum outstanding. */
function alOpen(string $id, string $due, int $position, int $ngultrum): OpenCharge
{
    return new OpenCharge($id, CarbonImmutable::parse($due), $position, Money::ngultrum($ngultrum), "Charge {$id}");
}

/**
 * The allocations as [charge id, amount] and the advance.
 *
 * @return array{list<array{string, string}>, string}
 */
function alRows(AllocationResult $result): array
{
    return [array_map(fn (array $a): array => [$a['chargeId'], $a['amount']->format()], $result->allocations), $result->advance->format()];
}

/**
 * @param  list<OpenCharge>  $open
 * @param  list<array{chargeId: string, amount: Money}>|null  $manual
 */
function alRefusal(int $ngultrum, array $open, ?array $manual): string
{
    try {
        Allocator::allocate(Money::ngultrum($ngultrum), $open, $manual);
    } catch (FieldError $e) {
        return "{$e->field}|{$e->messageKey}";
    }

    return 'allocated';
}

it('allocates oldest due first then by head order', function (): void {
    // Given out of order: last year's April tuition, this year's March development and March tuition, a hostel fee
    // due the same day as March tuition but of a later head, and two of one due day and head told apart by id.
    $open = [
        alOpen('c-hostel', '2027-03-10', 4, 3_000),
        alOpen('c-dev', '2027-03-10', 3, 2_000),
        alOpen('c-tui-b', '2027-03-10', 1, 1_000),
        alOpen('c-tui-a', '2027-03-10', 1, 1_000),
        alOpen('c-old', '2026-04-10', 1, 14_000),
    ];

    // Nu. 17,500: the old charge whole, then by head and id on the one day, and what is left goes part-way.
    expect(alRows(Allocator::allocate(Money::ngultrum(17_500), $open)))->toBe([[
        ['c-old', 'Nu. 14,000.00'],
        ['c-tui-a', 'Nu. 1,000.00'],
        ['c-tui-b', 'Nu. 1,000.00'],
        ['c-dev', 'Nu. 1,500.00'],
    ], 'Nu. 0.00']);

    // The due day wins over the head and the id; the head over the id.
    expect(alRows(Allocator::allocate(Money::ngultrum(1_000), [alOpen('a', '2027-03-11', 1, 1_000), alOpen('b', '2027-03-10', 9, 1_000)]))[0])->toBe([['b', 'Nu. 1,000.00']])
        ->and(alRows(Allocator::allocate(Money::ngultrum(1_000), [alOpen('a', '2027-03-10', 2, 1_000), alOpen('b', '2027-03-10', 1, 1_000)]))[0])->toBe([['b', 'Nu. 1,000.00']])
        ->and(alRows(Allocator::allocate(Money::ngultrum(1_000), [alOpen('b', '2027-03-10', 1, 1_000), alOpen('a', '2027-03-10', 1, 1_000)]))[0])->toBe([['a', 'Nu. 1,000.00']]);
});

it('puts what the open charges do not take to advance, and never allocates nothing', function (): void {
    // Nu. 20,000 for one Nu. 14,000 charge: Nu. 6,000 advance (D16). A charge with nothing outstanding is passed over.
    expect(alRows(Allocator::allocate(Money::ngultrum(20_000), [alOpen('settled', '2027-03-01', 1, 0), alOpen('march', '2027-03-10', 1, 14_000)])))
        ->toBe([[['march', 'Nu. 14,000.00']], 'Nu. 6,000.00']);

    // Exactly what is owed: nothing left; one chhetrum over: one chhetrum of advance.
    $march = [alOpen('march', '2027-03-10', 1, 14_000)];
    expect(alRows(Allocator::allocate(Money::ngultrum(14_000), $march)))->toBe([[['march', 'Nu. 14,000.00']], 'Nu. 0.00'])
        ->and(Allocator::allocate(Money::ngultrum(14_000)->plus(Money::chhetrum(1)), $march)->advance)->toEqual(Money::chhetrum(1));

    // Money that runs out stops there: no allocation of nothing to the charges after.
    $result = Allocator::allocate(Money::ngultrum(500), [alOpen('march', '2027-03-10', 1, 14_000), alOpen('april', '2027-04-10', 1, 14_000)]);
    expect(alRows($result))->toBe([[['march', 'Nu. 500.00']], 'Nu. 0.00'])
        ->and($result->allocated())->toEqual(Money::ngultrum(500));

    // No open charge: all of it advance.
    expect(alRows(Allocator::allocate(Money::ngultrum(5_000), [])))->toBe([[], 'Nu. 5,000.00']);
});

it('checks a manual split and refuses one over a charge\'s outstanding', function (): void {
    $open = [alOpen('march', '2027-03-10', 1, 14_000), alOpen('dev', '2027-03-10', 3, 2_000)];

    // The clerk's split stands as typed (the development fee first, part of March), the rest advance.
    $split = [['chargeId' => 'dev', 'amount' => Money::ngultrum(2_000)], ['chargeId' => 'march', 'amount' => Money::ngultrum(10_000)]];
    $result = Allocator::allocate(Money::ngultrum(15_000), $open, $split);
    expect(alRows($result))->toBe([[['dev', 'Nu. 2,000.00'], ['march', 'Nu. 10,000.00']], 'Nu. 3,000.00'])
        ->and($result->allocated())->toEqual(Money::ngultrum(12_000));

    // Exactly a charge's outstanding, and exactly the money: allowed; an empty split puts it all to advance.
    expect(alRows(Allocator::allocate(Money::ngultrum(14_000), $open, [['chargeId' => 'march', 'amount' => Money::ngultrum(14_000)]])))->toBe([[['march', 'Nu. 14,000.00']], 'Nu. 0.00'])
        ->and(alRows(Allocator::allocate(Money::ngultrum(1_000), $open, [])))->toBe([[], 'Nu. 1,000.00']);

    // One chhetrum over the charge's outstanding, or over the money; a charge not open, named twice, or given nothing.
    $over = Money::ngultrum(2_000)->plus(Money::chhetrum(1));
    expect(alRefusal(20_000, $open, [['chargeId' => 'dev', 'amount' => $over]]))->toBe('allocation|fees.payment.split_over_outstanding')
        ->and(alRefusal(1_999, $open, [['chargeId' => 'dev', 'amount' => Money::ngultrum(1_000)], ['chargeId' => 'march', 'amount' => Money::ngultrum(1_000)]]))->toBe('allocation|fees.payment.split_over_amount')
        ->and(alRefusal(20_000, $open, [['chargeId' => 'another', 'amount' => Money::ngultrum(1)]]))->toBe('allocation|fees.payment.split_not_open')
        ->and(alRefusal(20_000, $open, [['chargeId' => 'dev', 'amount' => Money::ngultrum(1)], ['chargeId' => 'dev', 'amount' => Money::ngultrum(1)]]))->toBe('allocation|fees.payment.split_twice')
        ->and(alRefusal(20_000, $open, [['chargeId' => 'dev', 'amount' => Money::zero()]]))->toBe('allocation|fees.payment.split_nothing');

    // Refused on the field the caller names (a payment's line), when it names one.
    try {
        Allocator::allocate(Money::ngultrum(1), $open, [['chargeId' => 'another', 'amount' => Money::ngultrum(1)]], 'lines.1.allocation');
        $field = null;
    } catch (FieldError $e) {
        $field = $e->field;
    }
    expect($field)->toBe('lines.1.allocation');
});

/** A payment line $line of payment $payment received on $on, with $ngultrum still held in advance. */
function alHeld(string $line, string $payment, string $on, int $ngultrum): HeldAdvance
{
    return new HeldAdvance($line, $payment, CarbonImmutable::parse($on), Money::ngultrum($ngultrum));
}

/**
 * What applying advance made, as [line, charge, amount].
 *
 * @param  list<HeldAdvance>  $held
 * @param  list<OpenCharge>  $open
 * @return list<array{string, string, string}>
 */
function alApplied(array $held, array $open): array
{
    return array_map(fn (array $a): array => [$a['lineId'], $a['chargeId'], $a['amount']->format()], Allocator::applyAdvance($held, $open));
}

it('applies advance oldest payment first, each line over what the lines before it left open', function (): void {
    // Given newest first: a Nu. 6,000 line of a June payment and a Nu. 10,000 line of a March one. The March
    // money goes first, oldest due first: April's tuition whole and Nu. 4,000 of May's; June's money then settles
    // the rest of May (Nu. 10,000 left of it, so all of its Nu. 6,000).
    $held = [alHeld('l-june', 'p-june', '2027-06-02', 6_000), alHeld('l-march', 'p-march', '2027-03-12', 10_000)];
    $open = [alOpen('may', '2027-05-10', 1, 14_000), alOpen('april', '2027-04-10', 1, 6_000)];

    expect(alApplied($held, $open))->toBe([
        ['l-march', 'april', 'Nu. 6,000.00'],
        ['l-march', 'may', 'Nu. 4,000.00'],
        ['l-june', 'may', 'Nu. 6,000.00'],
    ]);

    // More advance than is owed: what the charges do not take stays held (nothing applied of nothing).
    expect(alApplied([alHeld('l1', 'p1', '2027-03-12', 9_000), alHeld('l2', 'p2', '2027-03-13', 5_000)], [alOpen('april', '2027-04-10', 1, 8_000)]))
        ->toBe([['l1', 'april', 'Nu. 8,000.00']]);

    // Nothing open, or nothing held: nothing applied.
    expect(alApplied([alHeld('l1', 'p1', '2027-03-12', 9_000)], []))->toBe([])
        ->and(alApplied([], [alOpen('april', '2027-04-10', 1, 8_000)]))->toBe([]);
});

it('orders held advance by the day received, then the payment, then the line', function (): void {
    $april = [alOpen('april', '2027-04-10', 1, 1_000)];

    // The day received wins over the payment id; the payment over the line; the line last.
    expect(alApplied([alHeld('l-a', 'p-a', '2027-03-13', 1_000), alHeld('l-b', 'p-b', '2027-03-12', 1_000)], $april))->toBe([['l-b', 'april', 'Nu. 1,000.00']])
        ->and(alApplied([alHeld('l-a', 'p-b', '2027-03-12', 1_000), alHeld('l-b', 'p-a', '2027-03-12', 1_000)], $april))->toBe([['l-b', 'april', 'Nu. 1,000.00']])
        ->and(alApplied([alHeld('l-b', 'p-a', '2027-03-12', 1_000), alHeld('l-a', 'p-a', '2027-03-12', 1_000)], $april))->toBe([['l-a', 'april', 'Nu. 1,000.00']]);
});

it('normalises a bank journal number to its key: trimmed, upper case, no spaces or dashes', function (): void {
    expect(BankRefKey::normalise('  ab 12-34 '))->toBe('AB1234')
        ->and(BankRefKey::normalise("mb\t5566\u{2013}77"))->toBe('MB556677')
        ->and(BankRefKey::normalise('AB1234'))->toBe('AB1234')
        ->and(BankRefKey::normalise(' - - '))->toBe('');
});
