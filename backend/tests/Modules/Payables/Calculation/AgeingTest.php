<?php

declare(strict_types=1);

use App\Modules\Payables\Calculation\Ageing;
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

it('lists its buckets in order', function (): void {
    expect(Ageing::BUCKETS)->toBe(['not_due', '1_30', '31_60', '61_90', 'over_90']);
});
