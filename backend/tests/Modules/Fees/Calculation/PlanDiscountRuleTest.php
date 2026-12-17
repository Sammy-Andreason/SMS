<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\PlanDiscountRule;
use App\Platform\Money\Money;

// Whether a charge has earned its plan discount (pilot plan F2.2; spec 6.1; R28, R32), pure: the pilot's annual
// Nu. 1,50,000 with an offer of Nu. 7,500 by the last day, so a net price of Nu. 1,42,500.

/**
 * shouldBeInForce() for the pilot's charge, each fact given in ngultrum (the offer null for none), $inTimeChhetrum
 * added to the in-time money in chhetrum.
 */
function pdrInForce(?int $offer = 7_500, bool $ended = false, int $inTime = 142_500, int $allocated = 142_500, int $other = 0, int $concessions = 0, int $inTimeChhetrum = 0): bool
{
    return PlanDiscountRule::shouldBeInForce(
        Money::ngultrum(150_000),
        Money::ngultrum($concessions),
        $offer === null ? null : Money::ngultrum($offer),
        $ended,
        Money::ngultrum($inTime)->plus(Money::chhetrum($inTimeChhetrum)),
        Money::ngultrum($allocated)->plus(Money::chhetrum($inTimeChhetrum)),
        Money::ngultrum($other),
    );
}

it('says the discount should be in force exactly when there is an offer, nothing ended it, in-time money covers the net price, and it fits within the charge', function (): void {
    // All four hold: Nu. 1,42,500 received in time, nothing else on the charge.
    expect(pdrInForce())->toBeTrue()
        // Each condition alone turns the answer: no offer; a cancellation or write-off in force; in-time money short;
        // the allocations and other adjustments leave no room for the offer.
        ->and(pdrInForce(offer: null))->toBeFalse()
        ->and(pdrInForce(ended: true))->toBeFalse()
        ->and(pdrInForce(inTime: 100_000))->toBeFalse()
        ->and(pdrInForce(allocated: 142_500, other: 1))->toBeFalse();

    // A second child: a sibling concession of Nu. 7,500 in force makes the net price Nu. 1,35,000, and the concession
    // counts among the other adjustments.
    expect(pdrInForce(inTime: 135_000, allocated: 135_000, other: 7_500, concessions: 7_500))->toBeTrue()
        ->and(pdrInForce(inTime: 134_999, allocated: 135_000, other: 7_500, concessions: 7_500))->toBeFalse()
        // A 50% scholarship (Nu. 75,000 in force): Nu. 67,500 in time earns it; late Nu. 5,000 already on the charge
        // leaves no room for the offer (Nu. 72,500 + 75,000 + 7,500 is Nu. 1,55,000).
        ->and(pdrInForce(inTime: 67_500, allocated: 67_500, other: 75_000, concessions: 75_000))->toBeTrue()
        ->and(pdrInForce(inTime: 67_500, allocated: 72_500, other: 75_000, concessions: 75_000))->toBeFalse();
});

it('answers false for in-time money one chhetrum short of the net price, and true at exactly the net price', function (): void {
    expect(pdrInForce(inTime: 142_499, allocated: 142_499, inTimeChhetrum: 99))->toBeFalse()
        ->and(pdrInForce(inTime: 142_500, allocated: 142_500))->toBeTrue()
        // More in-time money than the net price covers it too, while it fits.
        ->and(PlanDiscountRule::shouldBeInForce(Money::ngultrum(150_000), Money::zero(), Money::ngultrum(7_500), false, Money::ngultrum(142_501), Money::ngultrum(142_500), Money::zero()))->toBeTrue();
});

it('answers false when late money has left less room than the offer, and true again once that money is gone', function (): void {
    // Nu. 1,42,500 in time and Nu. 7,500 late: the charge is full, so no room for the offer (R32).
    expect(pdrInForce(inTime: 142_500, allocated: 150_000))->toBeFalse()
        // One chhetrum of late money is enough to block it.
        ->and(PlanDiscountRule::shouldBeInForce(Money::ngultrum(150_000), Money::zero(), Money::ngultrum(7_500), false, Money::ngultrum(142_500), Money::ngultrum(142_500)->plus(Money::chhetrum(1)), Money::zero()))->toBeFalse()
        // The late money released: true again.
        ->and(pdrInForce(inTime: 142_500, allocated: 142_500))->toBeTrue();
});

it('gives the in-time room as the net price less the in-time money, never below nothing', function (): void {
    $room = fn (int $inTime, int $concessions = 0): string => PlanDiscountRule::inTimeRoom(Money::ngultrum(150_000), Money::ngultrum($concessions), Money::ngultrum(7_500), Money::ngultrum($inTime))->format();

    expect(PlanDiscountRule::netPrice(Money::ngultrum(150_000), Money::ngultrum(15_000), Money::ngultrum(7_500))->format())->toBe('Nu. 127,500.00')
        ->and($room(0))->toBe('Nu. 142,500.00')
        ->and($room(12_500))->toBe('Nu. 130,000.00')
        ->and($room(142_500))->toBe('Nu. 0.00')
        ->and($room(150_000))->toBe('Nu. 0.00')
        // A third child: less 10% (Nu. 15,000), so Nu. 1,27,500 is all in-time money may place.
        ->and($room(0, 15_000))->toBe('Nu. 127,500.00');
});

it('makes a plan discount a kind nobody asks for and nobody approves (R48)', function (): void {
    expect(AdjustmentKind::PlanDiscount->value)->toBe('plan_discount')
        ->and(AdjustmentKind::requestable())->not->toContain(AdjustmentKind::PlanDiscount)
        ->and(__('fees.adjustment.kind.plan_discount'))->toBe('Discount for paying in time')
        ->and(fn () => AdjustmentKind::PlanDiscount->approvePermission())->toThrow(LogicException::class);
});
