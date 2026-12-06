<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\OutstandingAgeing;
use App\Modules\Payables\Calculation\Ageing;
use App\Platform\Support\AgeingBuckets;
use Carbon\CarbonImmutable;

/*
 * A bill's age (design 8.1; plan E5): by how many days it is past its due day, in the buckets the fee ageing uses too.
 */

it('a bill due 45 days ago falls in 31 to 60 days', function (): void {
    $asOf = CarbonImmutable::parse('2026-11-15');

    expect(Ageing::bucket($asOf->subDays(45), $asOf))->toBe('31_60');
});

it('ages a bill into the five buckets at their bounds', function (int $days, string $bucket): void {
    $asOf = CarbonImmutable::parse('2026-11-15');

    expect(Ageing::bucket($asOf->subDays($days), $asOf))->toBe($bucket);
})->with([
    'due later' => [-3, 'not_due'],
    'due today' => [0, 'not_due'],
    'a day late' => [1, '1_30'],
    '30 days' => [30, '1_30'],
    '31 days' => [31, '31_60'],
    '60 days' => [60, '31_60'],
    '61 days' => [61, '61_90'],
    '90 days' => [90, '61_90'],
    '91 days' => [91, 'over_90'],
    'a year' => [365, 'over_90'],
]);

it('lists its buckets in order, each named from the shared bounds, and ages into exactly those', function (): void {
    $asOf = CarbonImmutable::parse('2026-11-15');
    $hit = [Ageing::bucket($asOf, $asOf)];
    foreach (AgeingBuckets::BOUNDS as $bound) {
        $hit[] = Ageing::bucket($asOf->subDays($bound), $asOf);
    }
    $hit[] = Ageing::bucket($asOf->subDays(AgeingBuckets::BOUNDS[array_key_last(AgeingBuckets::BOUNDS)] + 1), $asOf);

    expect(Ageing::buckets())->toBe(['not_due', '1_30', '31_60', '61_90', 'over_90'])
        ->and($hit)->toBe(Ageing::buckets())
        // Fees' columns are the same buckets, one per bound and two more.
        ->and(OutstandingAgeing::COLUMNS)->toBe(array_map(fn (string $key): string => preg_match('/^\d/', $key) === 1 ? 'days_'.$key : $key, AgeingBuckets::keys()));
});
