<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\InstalmentAmount;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Support\FeesTemplate;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;

it('the default schedule gives 14,000, 84,000 and 168,000', function (): void {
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

    // Monthly 12 x Nu. 14,000; half-yearly 2 x Nu. 84,000; annual 1 x Nu. 168,000: each Nu. 168,000 a year.
    expect($amounts)->toBe([
        'monthly' => [12, 1_400_000, 16_800_000],
        'half_yearly' => [2, 8_400_000, 16_800_000],
        'annual' => [1, 16_800_000, 16_800_000],
    ])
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
