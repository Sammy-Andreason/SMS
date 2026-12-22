<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\InstalmentAmount;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Support\FeesTemplate;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

it('the default schedule gives 14,000, 42,000, 84,000 and 168,000', function (): void {
    // From the template, not from literals here: tuition's one line (every class) and each plan's instalments and
    // months (D1, D2), at the school's rounding (fees.rounding, half-up to the ngultrum).
    $template = FeesTemplate::rows();
    expect($template['schedule']['lines'])->toBe([['head' => 'TUI', 'class' => null, 'amount' => 1_400_000]]);
    $monthly = Money::chhetrum($template['schedule']['lines'][0]['amount']);

    $amounts = [];
    foreach (FeePlan::cases() as $plan) {
        [$instalments, $months] = $template['calendar']['plans'][$plan->value];
        $each = InstalmentAmount::of($monthly, $months, $template['schedule']['plan_terms'][$plan->value], RoundingMode::HalfUpNgultrum);
        $amounts[$plan->value] = [$instalments, $each->chhetrum, $each->times($instalments)->chhetrum];
    }

    // Monthly 12 x Nu. 14,000; quarterly 4 x Nu. 42,000; half-yearly 2 x Nu. 84,000; annual 1 x Nu. 168,000: each Nu. 168,000 a year.
    expect($amounts)->toBe([
        'monthly' => [12, 1_400_000, 16_800_000],
        'quarterly' => [4, 4_200_000, 16_800_000],
        'half_yearly' => [2, 8_400_000, 16_800_000],
        'annual' => [1, 16_800_000, 16_800_000],
    ])
        ->and(Money::chhetrum($amounts['quarterly'][1])->format())->toBe('Nu. 42,000.00')
        ->and(Money::chhetrum($amounts['half_yearly'][1])->format())->toBe('Nu. 84,000.00')
        ->and(Money::chhetrum($amounts['annual'][1])->format())->toBe('Nu. 168,000.00');
});

it('applies a plan discount and rounds half-up to the ngultrum', function (): void {
    // Nu. 10,001 for six months at 5% off: 60,006 x 0.95 = 57,005.70, rounded to Nu. 57,006.
    expect(InstalmentAmount::of(Money::ngultrum(10_001), 6, '0.05', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(5_700_600)
        // The net is rounded, not the discount: Nu. 101 at a half off is 50.50, so Nu. 51 (101 less a rounded 51
        // would be 50); rounding down it is Nu. 50.
        ->and(InstalmentAmount::of(Money::ngultrum(101), 1, '0.5', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(5_100)
        ->and(InstalmentAmount::of(Money::ngultrum(101), 1, '0.500000', RoundingMode::DownNgultrum)->chhetrum)->toBe(5_000)
        // A rate of six places is taken exactly: Nu. 1,000,000 at 0.000001 off is Nu. 999,999.
        ->and(InstalmentAmount::of(Money::ngultrum(1_000_000), 1, '0.000001', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(99_999_900)
        // No discount and a whole month: the price itself, chhetrum and all when the rounding keeps them.
        ->and(InstalmentAmount::of(Money::chhetrum(1_400_050), 1, '0', RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(1_400_050)
        ->and(InstalmentAmount::of(Money::chhetrum(1_400_050), 1, '0', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(1_400_100)
        // A whole discount is nothing to pay.
        ->and(InstalmentAmount::of(Money::ngultrum(14_000), 6, '1', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(0)
        // Twelve months at no discount.
        ->and(InstalmentAmount::of(Money::ngultrum(14_000), 12, '0.000000', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(16_800_000);

    // A rate that is not a decimal from 0 to 1 is refused, never guessed at.
    foreach (['', 'five', '1.5', '-0.1', '1.0000001', '0.1234567', '2'] as $rate) {
        expect(fn () => InstalmentAmount::of(Money::ngultrum(100), 1, $rate, RoundingMode::HalfUpNgultrum))->toThrow(InvalidArgumentException::class);
    }
});

it('prices an instalment a price or rate change falls inside as its parts, each rounded, summed (phase C review I2)', function (): void {
    $month = fn (string $day): CarbonImmutable => CarbonImmutable::parse($day);
    $mode = RoundingMode::HalfUpNgultrum;

    // September at Nu. 14,000, October to February at Nu. 15,000: Nu. 89,000, as a monthly payer pays.
    $priced = [[$month('2026-09-01'), Money::ngultrum(14_000), '0']];
    foreach (['2026-10-01', '2026-11-01', '2026-12-01', '2027-01-01', '2027-02-01'] as $day) {
        $priced[] = [$month($day), Money::ngultrum(15_000), '0'];
    }
    expect(InstalmentAmount::over($priced, $mode)->format())->toBe('Nu. 89,000.00');

    // The rate alone changing splits too, and each part is priced and rounded once (ruling M2): Nu. 101 a month, a
    // third off from the second month, so 101 + round(202 x 0.666667) = 101 + 135 = Nu. 236.
    expect(InstalmentAmount::over([
        [$month('2026-03-01'), Money::ngultrum(101), '0'],
        [$month('2026-04-01'), Money::ngultrum(101), '0.333333'],
        [$month('2026-05-01'), Money::ngultrum(101), '0.333333'],
    ], $mode)->format())->toBe('Nu. 236.00')
        // Nothing priced is nothing.
        ->and(InstalmentAmount::over([], $mode)->format())->toBe('Nu. 0.00');
});

it('tells months priced alike by both the price and the rate, never one run into the other', function (): void {
    $key = fn (int $chhetrum, string $rate): string => InstalmentAmount::alike(Money::chhetrum($chhetrum), $rate);

    expect($key(1_400_000, '0'))->toBe($key(1_400_000, '0'))
        ->and($key(1_400_000, '0'))->not->toBe($key(1_500_000, '0'))
        ->and($key(1_400_000, '0'))->not->toBe($key(1_400_000, '0.1'))
        // Price and rate are kept apart: 1 at 0.5 is not 10 at .5, nor 51 at 0.
        ->and($key(1, '0.5'))->not->toBe($key(10, '.5'))
        ->and($key(1, '0.5'))->not->toBe($key(51, '0.'));
});

it('gives the discount of a pay-by instalment as the full price less the discounted one: Nu. 1,50,000 at 5% is Nu. 7,500', function (): void {
    $mode = RoundingMode::HalfUpNgultrum;

    // Nu. 12,500 a month for twelve months: Nu. 1,50,000 in full, Nu. 1,42,500 at 5% off, so the offer is Nu. 7,500.
    expect(InstalmentAmount::discount(Money::ngultrum(12_500), 12, '0.05', $mode)->format())->toBe('Nu. 7,500.00')
        // The net is exactly what a discount at issue would have charged, rounding and all: Nu. 10,001 for six months
        // is Nu. 60,006 in full and Nu. 57,006 at 5% off (57,005.70 rounded), so the discount is Nu. 3,000, not 3,000.30.
        ->and(InstalmentAmount::discount(Money::ngultrum(10_001), 6, '0.05', $mode)->chhetrum)->toBe(300_000)
        ->and(Money::ngultrum(60_006)->minus(InstalmentAmount::discount(Money::ngultrum(10_001), 6, '0.05', $mode))->chhetrum)
        ->toBe(InstalmentAmount::of(Money::ngultrum(10_001), 6, '0.05', $mode)->chhetrum)
        // No rate, no discount.
        ->and(InstalmentAmount::discount(Money::ngultrum(12_500), 12, '0', $mode)->chhetrum)->toBe(0);
});

it('rounds each quarterly instalment once, so four quarters may differ from the annual price by a ngultrum or two (ledger m30)', function (): void {
    // Nu. 10,001 a month at 5% off for each plan: a quarter is 30,003 x 0.95 = 28,502.85, so Nu. 28,503, four of them
    // Nu. 1,14,012; the year in one is 1,20,012 x 0.95 = 1,14,011.40, so Nu. 1,14,011. One ngultrum apart, as the
    // accountant was told (an owner question: each instalment is rounded once, never the year split).
    $quarter = InstalmentAmount::of(Money::ngultrum(10_001), 3, '0.05', RoundingMode::HalfUpNgultrum);
    $year = InstalmentAmount::of(Money::ngultrum(10_001), 12, '0.05', RoundingMode::HalfUpNgultrum);

    expect($quarter->format())->toBe('Nu. 28,503.00')
        ->and($quarter->times(4)->format())->toBe('Nu. 114,012.00')
        ->and($year->format())->toBe('Nu. 114,011.00')
        ->and($quarter->times(4)->minus($year)->format())->toBe('Nu. 1.00');
});
