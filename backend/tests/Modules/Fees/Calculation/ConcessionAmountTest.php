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

it('takes a 5% sibling concession on the full Nu. 1,50,000 of a pay-by charge: Nu. 7,500', function (): void {
    // An annual charge issued in full at Nu. 12,500 a month, carrying the plan's 5% offer of Nu. 7,500 (pilot plan F2.1).
    $first = CarbonImmutable::parse('2026-03-01');
    $payBy = new ExpectedCharge('tuition', FeeBasis::Plan, $first, CarbonImmutable::parse('2027-02-28'), 12, 'row', 'line',
        Money::ngultrum(12_500), Money::ngultrum(150_000), $first, $first->addDays(9), [], Money::ngultrum(7_500), '0.050000', 30);

    // The sibling discount is a share of the charge's amount, the full price: Nu. 7,500, as the school's document has it.
    expect(caAmount(caPercent('0.05'), $payBy))->toBe('Nu. 7,500.00')
        ->and($payBy->withConcessions([caPercent('0.05')], RoundingMode::HalfUpNgultrum)->concessions[0]->amount->format())->toBe('Nu. 7,500.00');
});

it('still takes it on the reduced Nu. 1,42,500 when the discount is at issue: Nu. 7,125, so Nu. 1,35,375 is charged', function (): void {
    // Unchanged for existing schools: no pay-by days, so the charge is the discounted price and carries no offer.
    $atIssue = caCharge(months: 12, amount: Money::ngultrum(142_500));
    $written = $atIssue->withConcessions([caPercent('0.05')], RoundingMode::HalfUpNgultrum);

    expect(caAmount(caPercent('0.05'), $atIssue))->toBe('Nu. 7,125.00')
        ->and($atIssue->amount->minus($written->concessions[0]->amount)->format())->toBe('Nu. 135,375.00')
        ->and($written->planDiscount)->toBeNull();
});

it('counts no month of a fixed concession that already carries it, and takes a percentage whatever was given (review I1)', function (): void {
    $fixed = caFixed(2_000, to: '2026-07-01');
    $charge = caCharge(months: 6);

    // March to August, ended with July: five months; with April and June given already, three; a month given that the
    // charge or the concession does not reach changes nothing.
    expect(ConcessionAmount::for($fixed, $charge, RoundingMode::HalfUpNgultrum, ['2026-04-01', '2026-06-01'])?->format())->toBe('Nu. 6,000.00')
        ->and(ConcessionAmount::for($fixed, $charge, RoundingMode::HalfUpNgultrum, ['2026-08-01', '2026-02-01'])?->format())->toBe('Nu. 10,000.00')
        // The first month given: the later ones still count.
        ->and(ConcessionAmount::for($fixed, $charge, RoundingMode::HalfUpNgultrum, ['2026-03-01'])?->format())->toBe('Nu. 8,000.00')
        // Every month given: nothing is written.
        ->and(ConcessionAmount::for($fixed, $charge, RoundingMode::HalfUpNgultrum, ['2026-03-01', '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01']))->toBeNull()
        // A percentage is a share of this charge's own amount.
        ->and(ConcessionAmount::for(caPercent('0.25'), $charge, RoundingMode::HalfUpNgultrum, ['2026-03-01', '2026-04-01'])?->format())->toBe('Nu. 21,000.00');

    // Through the charge: each concession with its own months given, the others untouched.
    $other = new FeeConcessionFacts('c-2', 'tuition', ConcessionMethod::FixedPerMonth, null, Money::ngultrum(500), CarbonImmutable::parse('2026-03-01'), null);
    $written = $charge->withConcessions([$fixed, $other], RoundingMode::HalfUpNgultrum, ['c-1' => ['2026-03-01', '2026-04-01']]);
    expect(array_map(fn ($one): array => [$one->concessionId, $one->amount->format()], $written->concessions))->toBe([['c-1', 'Nu. 6,000.00'], ['c-2', 'Nu. 3,000.00']]);
});
