<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\ConcessionAmount;
use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeeBasis;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

// Worked examples on the template's Nu. 14,000 a month (pure: no database).

/** A tuition charge of $months months from $from, at Nu. 14,000 a month unless $amount says otherwise. */
function caCharge(string $from = '2026-03-01', ?int $months = 1, ?Money $amount = null, string $head = 'tuition', FeeBasis $basis = FeeBasis::Plan): ExpectedCharge
{
    $first = CarbonImmutable::parse($from);
    $count = $months ?? 12;

    return new ExpectedCharge($head, $basis, $first, $first->addMonths($count - 1)->endOfMonth()->startOfDay(), $months, 'row', 'line',
        Money::ngultrum(14_000), $amount ?? Money::ngultrum(14_000 * $count), $first, $first->addDays(9));
}

function caPercent(string $rate, string $from = '2026-03-01', ?string $to = null, string $head = 'tuition'): FeeConcessionFacts
{
    return new FeeConcessionFacts('c-1', $head, ConcessionMethod::Percent, $rate, null, CarbonImmutable::parse($from), $to === null ? null : CarbonImmutable::parse($to));
}

function caFixed(int $ngultrum, string $from = '2026-03-01', ?string $to = null): FeeConcessionFacts
{
    return new FeeConcessionFacts('c-1', 'tuition', ConcessionMethod::FixedPerMonth, null, Money::ngultrum($ngultrum), CarbonImmutable::parse($from), $to === null ? null : CarbonImmutable::parse($to));
}

function caAmount(FeeConcessionFacts $concession, ExpectedCharge $charge, RoundingMode $mode = RoundingMode::HalfUpNgultrum): ?string
{
    return ConcessionAmount::for($concession, $charge, $mode)?->format();
}

it('rounds a percent concession half-up to the ngultrum', function (): void {
    // A third of Nu. 14,000 is Nu. 4,666.662: Nu. 4,667. Of Nu. 1,401: Nu. 467 exactly at a third (rounded up from 466.99953).
    expect(caAmount(caPercent('0.333333'), caCharge()))->toBe('Nu. 4,667.00')
        ->and(caAmount(caPercent('0.333333'), caCharge(amount: Money::ngultrum(1_401))))->toBe('Nu. 467.00')
        // An exact half rounds up: 50% of Nu. 1,001 is Nu. 500.50, so Nu. 501; rounding down keeps Nu. 500.
        ->and(caAmount(caPercent('0.5'), caCharge(amount: Money::ngultrum(1_001))))->toBe('Nu. 501.00')
        ->and(caAmount(caPercent('0.5'), caCharge(amount: Money::ngultrum(1_001)), RoundingMode::DownNgultrum))->toBe('Nu. 500.00')
        // 25% of Nu. 14,000 (D11's scholarship) and of a half-year's Nu. 84,000.
        ->and(caAmount(caPercent('0.25'), caCharge()))->toBe('Nu. 3,500.00')
        ->and(caAmount(caPercent('0.25'), caCharge(months: 6)))->toBe('Nu. 21,000.00')
        // A whole scholarship is the whole charge.
        ->and(caAmount(caPercent('1'), caCharge(months: 6)))->toBe('Nu. 84,000.00');
});

it('gives nothing for a rate that rounds to nothing', function (): void {
    expect(caAmount(caPercent('0.000001'), caCharge()))->toBeNull()
        ->and(caAmount(caPercent('0'), caCharge()))->toBeNull();
});

it('applies only to its head, and only when in force for the charge\'s first month', function (): void {
    expect(caAmount(caPercent('0.25', head: 'hostel'), caCharge()))->toBeNull()
        // From April: not in force in March, so a March-to-August charge gets nothing, an April one does.
        ->and(caAmount(caPercent('0.25', from: '2026-04-01'), caCharge(months: 6)))->toBeNull()
        ->and(caAmount(caPercent('0.25', from: '2026-04-01'), caCharge('2026-04-01')))->toBe('Nu. 3,500.00')
        // Ended with March: in force for March (its last month, included), not for April.
        ->and(caAmount(caPercent('0.25', to: '2026-03-01'), caCharge()))->toBe('Nu. 3,500.00')
        ->and(caAmount(caPercent('0.25', to: '2026-03-01'), caCharge('2026-04-01')))->toBeNull()
        // Started before the charge's first month, open-ended: in force.
        ->and(caAmount(caPercent('0.25', from: '2026-03-01'), caCharge('2026-09-01')))->toBe('Nu. 3,500.00');
});

it('gives a fixed concession for each month the charge covers within the concession\'s months, capped at the charge', function (): void {
    expect(caAmount(caFixed(2_000), caCharge()))->toBe('Nu. 2,000.00')
        ->and(caAmount(caFixed(2_000), caCharge(months: 6)))->toBe('Nu. 12,000.00')
        // Ended with May: March, April and May of a March-to-August charge.
        ->and(caAmount(caFixed(2_000, to: '2026-05-01'), caCharge(months: 6)))->toBe('Nu. 6,000.00')
        // Ended with March itself: one month.
        ->and(caAmount(caFixed(2_000, to: '2026-03-01'), caCharge(months: 6)))->toBe('Nu. 2,000.00')
        // More than the charge: the charge.
        ->and(caAmount(caFixed(15_000), caCharge()))->toBe('Nu. 14,000.00')
        ->and(caAmount(caFixed(14_000), caCharge()))->toBe('Nu. 14,000.00')
        // A charge less its plan discount is the cap, not the months' price.
        ->and(caAmount(caFixed(14_000), caCharge(months: 6, amount: Money::ngultrum(80_000))))->toBe('Nu. 80,000.00');
});

it('gives a fixed concession nothing on a charge with no months', function (): void {
    expect(caAmount(caFixed(2_000), caCharge(months: null, amount: Money::ngultrum(5_000), basis: FeeBasis::OncePerYear)))->toBeNull()
        // A percent one applies to the whole once charge.
        ->and(caAmount(caPercent('0.1'), caCharge(months: null, amount: Money::ngultrum(5_000), basis: FeeBasis::OncePerYear)))->toBe('Nu. 500.00');
});
