<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\InstalmentAmount;
use App\Modules\Fees\Calculation\PriceBook;
use App\Modules\Fees\Calculation\PricedLine;
use App\Modules\Fees\Calculation\PriceVersion;
use App\Modules\Fees\FeePlan;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A version from $from with $lines ([line id, head, class or null, ngultrum]) and $rates.
 *
 * @param  list<array{string, string, string|null, int}>  $lines
 * @param  array<string, string>  $rates
 */
function priceVersion(string $from, array $lines, array $rates = []): PriceVersion
{
    return new PriceVersion(
        CarbonImmutable::parse($from),
        array_map(fn (array $line): array => ['id' => $line[0], 'head_id' => $line[1], 'class_id' => $line[2], 'amount' => Money::ngultrum($line[3])], $lines),
        $rates,
    );
}

/**
 * [line id, amount] of a price, or null.
 *
 * @return array{string, string}|null
 */
function priced(?PricedLine $line): ?array
{
    return $line === null ? null : [$line->lineId, $line->amount->format()];
}

function feeMonth(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

it('a class price overrides the all-classes price', function (): void {
    // Tuition Nu. 14,000 for every class, Nu. 15,000 for class VII; hostel only for class VII.
    $book = new PriceBook([priceVersion('2026-03-01', [
        ['tui-vii', 'tuition', 'class-vii', 15_000],
        ['tui-all', 'tuition', null, 14_000],
        ['hos-vii', 'hostel', 'class-vii', 9_000],
    ])]);

    expect(priced($book->unitPrice('tuition', 'class-vii', feeMonth('2026-03-01'))))->toBe(['tui-vii', 'Nu. 15,000.00'])
        ->and(priced($book->unitPrice('tuition', 'class-i', feeMonth('2026-03-01'))))->toBe(['tui-all', 'Nu. 14,000.00'])
        // A class line for one class prices no other.
        ->and($book->unitPrice('hostel', 'class-i', feeMonth('2026-03-01')))->toBeNull()
        ->and(priced($book->unitPrice('hostel', 'class-vii', feeMonth('2026-03-01'))))->toBe(['hos-vii', 'Nu. 9,000.00']);

    // Whichever order the lines come in.
    $reversed = new PriceBook([priceVersion('2026-03-01', [['tui-all', 'tuition', null, 14_000], ['tui-vii', 'tuition', 'class-vii', 15_000]])]);
    expect(priced($reversed->unitPrice('tuition', 'class-vii', feeMonth('2026-03-01'))))->toBe(['tui-vii', 'Nu. 15,000.00']);
});

it('the price for a month comes from the latest version on or before it', function (): void {
    // March's prices, then a rise from September, then one from January (the year's tail, R4); given out of order.
    $book = new PriceBook([
        priceVersion('2026-09-01', [['sep', 'tuition', null, 15_000]], ['half_yearly' => '0.05']),
        priceVersion('2026-03-01', [['mar', 'tuition', null, 14_000]], ['half_yearly' => '0.02', 'annual' => '0.1']),
        priceVersion('2027-01-01', [['jan', 'tuition', null, 16_000]]),
    ]);

    expect($book->unitPrice('tuition', 'class-i', feeMonth('2026-02-01')))->toBeNull()
        ->and(priced($book->unitPrice('tuition', 'class-i', feeMonth('2026-03-01'))))->toBe(['mar', 'Nu. 14,000.00'])
        ->and(priced($book->unitPrice('tuition', 'class-i', feeMonth('2026-08-01'))))->toBe(['mar', 'Nu. 14,000.00'])
        ->and(priced($book->unitPrice('tuition', 'class-i', feeMonth('2026-09-01'))))->toBe(['sep', 'Nu. 15,000.00'])
        ->and(priced($book->unitPrice('tuition', 'class-i', feeMonth('2026-12-01'))))->toBe(['sep', 'Nu. 15,000.00'])
        ->and(priced($book->unitPrice('tuition', 'class-i', feeMonth('2027-02-01'))))->toBe(['jan', 'Nu. 16,000.00'])
        // The plan discounts follow the same version; a plan with no term, or a month with no version, has none.
        // Each written as numeric(9,6) gives it back (re-review R2).
        ->and($book->discountRate(FeePlan::HalfYearly, feeMonth('2026-08-01')))->toBe('0.020000')
        ->and($book->discountRate(FeePlan::Annual, feeMonth('2026-08-01')))->toBe('0.100000')
        ->and($book->discountRate(FeePlan::HalfYearly, feeMonth('2026-09-01')))->toBe('0.050000')
        ->and($book->discountRate(FeePlan::Annual, feeMonth('2026-09-01')))->toBe('0.000000')
        ->and($book->discountRate(FeePlan::Monthly, feeMonth('2027-01-01')))->toBe('0.000000')
        ->and($book->discountRate(FeePlan::HalfYearly, feeMonth('2026-02-01')))->toBe('0.000000');
});

it('gives one rate one way, whichever version it comes from, so a run never splits on how a rate is written (phase C re-review R2)', function (): void {
    // A version with no annual term (the fallback '0') beside one that stores it ('0.000000'), and one rate typed two ways.
    $book = new PriceBook([
        priceVersion('2026-03-01', [['mar', 'tuition', null, 14_000]], ['half_yearly' => '0.1']),
        priceVersion('2026-09-01', [['sep', 'tuition', null, 14_000]], ['half_yearly' => '0.100000', 'annual' => '0.000000']),
        priceVersion('2026-12-01', [['dec', 'tuition', null, 14_000]], ['half_yearly' => '0.1000004']),
    ]);
    $alike = fn (FeePlan $plan, string $month): string => InstalmentAmount::alike(Money::ngultrum(14_000), $book->discountRate($plan, feeMonth($month)));

    expect($alike(FeePlan::Annual, '2026-03-01'))->toBe($alike(FeePlan::Annual, '2026-09-01'))
        ->and($alike(FeePlan::HalfYearly, '2026-03-01'))->toBe($alike(FeePlan::HalfYearly, '2026-09-01'))
        // To numeric(9,6)'s six places, no more.
        ->and($alike(FeePlan::HalfYearly, '2026-12-01'))->toBe($alike(FeePlan::HalfYearly, '2026-09-01'))
        ->and($book->discountRate(FeePlan::HalfYearly, feeMonth('2026-12-01')))->toBe('0.100000');
});

it('gives no price for a head with no line, so it is not charged', function (): void {
    // Development is priced in March only: the September version, a whole price list, leaves it out.
    $book = new PriceBook([
        priceVersion('2026-03-01', [['tui', 'tuition', null, 14_000], ['dev', 'development', null, 2_000]]),
        priceVersion('2026-09-01', [['tui-2', 'tuition', null, 15_000]]),
    ]);

    expect($book->unitPrice('mess', 'class-i', feeMonth('2026-03-01')))->toBeNull()
        ->and(priced($book->unitPrice('development', 'class-i', feeMonth('2026-03-01'))))->toBe(['dev', 'Nu. 2,000.00'])
        ->and($book->unitPrice('development', 'class-i', feeMonth('2026-09-01')))->toBeNull()
        ->and((new PriceBook([]))->unitPrice('tuition', 'class-i', feeMonth('2026-03-01')))->toBeNull();
});

it('gives each plan\'s pay-by days from the version in force, and none where a version sets none', function (): void {
    $book = new PriceBook([
        new PriceVersion(feeMonth('2026-03-01'), [], ['annual' => '0.05', 'half_yearly' => '0.02'], ['annual' => 30, 'half_yearly' => null]),
        new PriceVersion(feeMonth('2026-09-01'), [], ['annual' => '0.05'], ['annual' => 15]),
        priceVersion('2027-01-01', []),
    ]);

    expect($book->payByDays(FeePlan::Annual, feeMonth('2026-03-01')))->toBe(30)
        ->and($book->payByDays(FeePlan::Annual, feeMonth('2026-08-01')))->toBe(30)
        ->and($book->payByDays(FeePlan::Annual, feeMonth('2026-09-01')))->toBe(15)
        // A plan whose term sets none, a plan with no term, a version with none at all, and a month before every version.
        ->and($book->payByDays(FeePlan::HalfYearly, feeMonth('2026-03-01')))->toBeNull()
        ->and($book->payByDays(FeePlan::Monthly, feeMonth('2026-03-01')))->toBeNull()
        ->and($book->payByDays(FeePlan::Annual, feeMonth('2027-01-01')))->toBeNull()
        ->and($book->payByDays(FeePlan::Annual, feeMonth('2026-02-01')))->toBeNull()
        ->and((new PriceVersion(feeMonth('2026-03-01'), [], [], ['quarterly' => 0]))->payByDays(FeePlan::Quarterly))->toBe(0);
});
