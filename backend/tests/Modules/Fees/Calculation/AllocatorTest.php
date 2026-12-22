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

/** The day the money in these examples was received: any day, for charges with no offer. */
function alDay(): CarbonImmutable
{
    return CarbonImmutable::parse('2027-03-12');
}

/**
 * The pilot's annual charge $id with a pay-by offer (pilot plan F2.2): Nu. 1,50,000 with Nu. $concessions in force,
 * Nu. 7,500 off if paid by 31 March 2027, Nu. $inTime already on it from money received in time and $outstanding
 * still owed.
 */
function alOffer(string $id, int $outstanding, int $inTime = 0, int $concessions = 0, string $due = '2027-03-10'): OpenCharge
{
    return new OpenCharge($id, CarbonImmutable::parse($due), 1, Money::ngultrum($outstanding), "Charge {$id}",
        Money::ngultrum(7_500), CarbonImmutable::parse('2027-03-31'), Money::ngultrum($inTime), Money::ngultrum(150_000), Money::ngultrum($concessions));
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
        Allocator::allocate(Money::ngultrum($ngultrum), $open, alDay(), $manual);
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
    expect(alRows(Allocator::allocate(Money::ngultrum(17_500), $open, alDay())))->toBe([[
        ['c-old', 'Nu. 14,000.00'],
        ['c-tui-a', 'Nu. 1,000.00'],
        ['c-tui-b', 'Nu. 1,000.00'],
        ['c-dev', 'Nu. 1,500.00'],
    ], 'Nu. 0.00']);

    // The due day wins over the head and the id; the head over the id.
    expect(alRows(Allocator::allocate(Money::ngultrum(1_000), [alOpen('a', '2027-03-11', 1, 1_000), alOpen('b', '2027-03-10', 9, 1_000)], alDay()))[0])->toBe([['b', 'Nu. 1,000.00']])
        ->and(alRows(Allocator::allocate(Money::ngultrum(1_000), [alOpen('a', '2027-03-10', 2, 1_000), alOpen('b', '2027-03-10', 1, 1_000)], alDay()))[0])->toBe([['b', 'Nu. 1,000.00']])
        ->and(alRows(Allocator::allocate(Money::ngultrum(1_000), [alOpen('b', '2027-03-10', 1, 1_000), alOpen('a', '2027-03-10', 1, 1_000)], alDay()))[0])->toBe([['a', 'Nu. 1,000.00']]);
});

it('puts what the open charges do not take to advance, and never allocates nothing', function (): void {
    // Nu. 20,000 for one Nu. 14,000 charge: Nu. 6,000 advance (D16). A charge with nothing outstanding is passed over.
    expect(alRows(Allocator::allocate(Money::ngultrum(20_000), [alOpen('settled', '2027-03-01', 1, 0), alOpen('march', '2027-03-10', 1, 14_000)], alDay())))
        ->toBe([[['march', 'Nu. 14,000.00']], 'Nu. 6,000.00']);

    // Exactly what is owed: nothing left; one chhetrum over: one chhetrum of advance.
    $march = [alOpen('march', '2027-03-10', 1, 14_000)];
    expect(alRows(Allocator::allocate(Money::ngultrum(14_000), $march, alDay())))->toBe([[['march', 'Nu. 14,000.00']], 'Nu. 0.00'])
        ->and(Allocator::allocate(Money::ngultrum(14_000)->plus(Money::chhetrum(1)), $march, alDay())->advance)->toEqual(Money::chhetrum(1));

    // Money that runs out stops there: no allocation of nothing to the charges after.
    $result = Allocator::allocate(Money::ngultrum(500), [alOpen('march', '2027-03-10', 1, 14_000), alOpen('april', '2027-04-10', 1, 14_000)], alDay());
    expect(alRows($result))->toBe([[['march', 'Nu. 500.00']], 'Nu. 0.00'])
        ->and($result->allocated())->toEqual(Money::ngultrum(500));

    // No open charge: all of it advance.
    expect(alRows(Allocator::allocate(Money::ngultrum(5_000), [], alDay())))->toBe([[], 'Nu. 5,000.00']);
});

it('checks a manual split and refuses one over a charge\'s outstanding', function (): void {
    $open = [alOpen('march', '2027-03-10', 1, 14_000), alOpen('dev', '2027-03-10', 3, 2_000)];

    // The clerk's split stands as typed (the development fee first, part of March), the rest advance.
    $split = [['chargeId' => 'dev', 'amount' => Money::ngultrum(2_000)], ['chargeId' => 'march', 'amount' => Money::ngultrum(10_000)]];
    $result = Allocator::allocate(Money::ngultrum(15_000), $open, alDay(), $split);
    expect(alRows($result))->toBe([[['dev', 'Nu. 2,000.00'], ['march', 'Nu. 10,000.00']], 'Nu. 3,000.00'])
        ->and($result->allocated())->toEqual(Money::ngultrum(12_000));

    // Exactly a charge's outstanding, and exactly the money: allowed; an empty split puts it all to advance.
    expect(alRows(Allocator::allocate(Money::ngultrum(14_000), $open, alDay(), [['chargeId' => 'march', 'amount' => Money::ngultrum(14_000)]])))->toBe([[['march', 'Nu. 14,000.00']], 'Nu. 0.00'])
        ->and(alRows(Allocator::allocate(Money::ngultrum(1_000), $open, alDay(), [])))->toBe([[], 'Nu. 1,000.00']);

    // One chhetrum over the charge's outstanding, or over the money; a charge not open, named twice, or given nothing.
    $over = Money::ngultrum(2_000)->plus(Money::chhetrum(1));
    expect(alRefusal(20_000, $open, [['chargeId' => 'dev', 'amount' => $over]]))->toBe('allocation|fees.payment.split_over_outstanding')
        ->and(alRefusal(1_999, $open, [['chargeId' => 'dev', 'amount' => Money::ngultrum(1_000)], ['chargeId' => 'march', 'amount' => Money::ngultrum(1_000)]]))->toBe('allocation|fees.payment.split_over_amount')
        ->and(alRefusal(20_000, $open, [['chargeId' => 'another', 'amount' => Money::ngultrum(1)]]))->toBe('allocation|fees.payment.split_not_open')
        ->and(alRefusal(20_000, $open, [['chargeId' => 'dev', 'amount' => Money::ngultrum(1)], ['chargeId' => 'dev', 'amount' => Money::ngultrum(1)]]))->toBe('allocation|fees.payment.split_twice')
        ->and(alRefusal(20_000, $open, [['chargeId' => 'dev', 'amount' => Money::zero()]]))->toBe('allocation|fees.payment.split_nothing');

    // Refused on the field the caller names (a payment's line), when it names one.
    try {
        Allocator::allocate(Money::ngultrum(1), $open, alDay(), [['chargeId' => 'another', 'amount' => Money::ngultrum(1)]], 'lines.1.allocation');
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

it('places no more than the net price from money received in time, the full outstanding from money received late, and treats a charge with no offer as today', function (): void {
    $annual = alOffer('annual', 150_000);

    // Nu. 1,50,000 received on 31 March: Nu. 1,42,500 on the charge, Nu. 7,500 held (R28, N10).
    expect(alRows(Allocator::allocate(Money::ngultrum(150_000), [$annual], CarbonImmutable::parse('2027-03-31'))))->toBe([[['annual', 'Nu. 142,500.00']], 'Nu. 7,500.00'])
        // The same received on 1 April: late, so the full outstanding is open.
        ->and(alRows(Allocator::allocate(Money::ngultrum(150_000), [$annual], CarbonImmutable::parse('2027-04-01'))))->toBe([[['annual', 'Nu. 150,000.00']], 'Nu. 0.00'])
        // Nu. 12,500 in time already on it: Nu. 1,30,000 more is all in-time money may place, and what follows it in the
        // default order takes the rest.
        ->and(alRows(Allocator::allocate(Money::ngultrum(140_000), [alOffer('annual', 137_500, 12_500), alOpen('dev', '2027-04-10', 3, 3_000)], CarbonImmutable::parse('2027-03-20'))))
        ->toBe([[['annual', 'Nu. 130,000.00'], ['dev', 'Nu. 3,000.00']], 'Nu. 7,000.00'])
        // A sibling concession of Nu. 7,500 in force: Nu. 1,35,000 is the net price.
        ->and(alRows(Allocator::allocate(Money::ngultrum(142_500), [alOffer('annual', 142_500, 0, 7_500)], CarbonImmutable::parse('2027-03-31'))))->toBe([[['annual', 'Nu. 135,000.00']], 'Nu. 7,500.00'])
        // A charge with no offer: as today, whatever the day.
        ->and(alRows(Allocator::allocate(Money::ngultrum(20_000), [alOpen('march', '2027-03-10', 1, 14_000)], CarbonImmutable::parse('2027-03-01'))))->toBe([[['march', 'Nu. 14,000.00']], 'Nu. 6,000.00']);

    // What the form shows as open: the net price in time, the full price late, nothing more once in-time money covers
    // the net price (the discount fills the rest).
    expect($annual->openFor(CarbonImmutable::parse('2027-03-31'))->format())->toBe('Nu. 142,500.00')
        ->and($annual->openFor(CarbonImmutable::parse('2027-04-01'))->format())->toBe('Nu. 150,000.00')
        ->and(alOffer('annual', 7_500, 142_500)->openFor(CarbonImmutable::parse('2027-04-01'))->format())->toBe('Nu. 0.00')
        // Late money already on the charge (Nu. 2,500, then Nu. 1,42,500 dated back into March): the offer no longer
        // fits, so the Nu. 5,000 left is open to anyone (R32).
        ->and(alOffer('annual', 5_000, 142_500)->openFor(CarbonImmutable::parse('2027-04-02'))->format())->toBe('Nu. 5,000.00');

    // A clerk's split that puts more than the net price on the charge from in-time money is refused; late, it is not.
    $split = [['chargeId' => 'annual', 'amount' => Money::ngultrum(142_500)->plus(Money::chhetrum(1))]];
    try {
        Allocator::allocate(Money::ngultrum(150_000), [$annual], CarbonImmutable::parse('2027-03-31'), $split);
        $refused = null;
    } catch (FieldError $e) {
        $refused = "{$e->field}|{$e->messageKey}";
    }
    expect($refused)->toBe('allocation|fees.payment.split_over_outstanding')
        ->and(Allocator::allocate(Money::ngultrum(150_000), [$annual], CarbonImmutable::parse('2027-04-01'), $split)->allocated()->format())->toBe('Nu. 142,500.01');
});

it('carries the in-time money from one held line to the next in applyAdvance, and closes a charge whose in-time money has reached its net price', function (): void {
    // Nu. 12,500 of November and Nu. 1,37,500 of February, both in time: Nu. 1,42,500 lands on the charge and Nu. 7,500
    // of February's line stays held (review I3).
    expect(alApplied([alHeld('l-feb', 'p-feb', '2027-02-10', 137_500), alHeld('l-nov', 'p-nov', '2026-11-20', 12_500)], [alOffer('annual', 150_000)]))->toBe([
        ['l-nov', 'annual', 'Nu. 12,500.00'],
        ['l-feb', 'annual', 'Nu. 130,000.00'],
    ]);

    // Once in-time money reaches the net price the charge is closed for the rest of the pass: a late line after it
    // places nothing on it, and goes on to the next charge.
    expect(alApplied([alHeld('l-mar', 'p-mar', '2027-03-15', 142_500), alHeld('l-apr', 'p-apr', '2027-04-05', 10_000)], [alOffer('annual', 150_000), alOpen('dev', '2027-04-10', 3, 3_000)]))->toBe([
        ['l-mar', 'annual', 'Nu. 142,500.00'],
        ['l-apr', 'dev', 'Nu. 3,000.00'],
    ]);

    // In-time money short of the net price leaves it open: a late line fills it to the full price.
    expect(alApplied([alHeld('l-mar', 'p-mar', '2027-03-15', 100_000), alHeld('l-apr', 'p-apr', '2027-04-05', 60_000)], [alOffer('annual', 150_000)]))->toBe([
        ['l-mar', 'annual', 'Nu. 100,000.00'],
        ['l-apr', 'annual', 'Nu. 50,000.00'],
    ]);
});

it('normalises a bank journal number to its key: trimmed, upper case, no spaces or dashes', function (): void {
    expect(BankRefKey::normalise('  ab 12-34 '))->toBe('AB1234')
        ->and(BankRefKey::normalise("mb\t5566\u{2013}77"))->toBe('MB556677')
        ->and(BankRefKey::normalise('AB1234'))->toBe('AB1234')
        ->and(BankRefKey::normalise(' - - '))->toBe('');
});

it('caps money received in time only while the discount can still be earned: not once late money stands on the charge, nor once the money on it passes the net price', function (): void {
    $inTime = CarbonImmutable::parse('2027-03-20');
    // Nu. 5,000 received late is on the charge (Nu. 1,45,000 outstanding, nothing in time): the in-time money can never
    // reach the net price within the charge, so it is placed as any other money, and nothing is left owed or held.
    expect(alOffer('a', 145_000)->openFor($inTime)->format())->toBe('Nu. 145,000.00')
        // A concession of Nu. 5,000 since the in-time Nu. 1,42,500 (the net price is now Nu. 1,37,500): Nu. 2,500 is
        // left, and in-time money may settle it.
        ->and(alOffer('a', 2_500, 142_500, 5_000)->openFor($inTime)->format())->toBe('Nu. 2,500.00')
        // While it can still be earned, the cap stands: nothing on it, Nu. 1,42,500; half of it in time, the rest of it.
        ->and(alOffer('a', 150_000)->openFor($inTime)->format())->toBe('Nu. 142,500.00')
        ->and(alOffer('a', 75_000, 75_000)->openFor($inTime)->format())->toBe('Nu. 67,500.00');
});
