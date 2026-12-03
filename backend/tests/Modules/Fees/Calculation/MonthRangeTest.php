<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\MonthRange;
use Carbon\CarbonImmutable;

// The months an adjustment took of a charge's (pure: no database), as a list (C16 fix round 1).

/**
 * The months as Y-m, keys kept.
 *
 * @param  list<CarbonImmutable>  $months
 * @return array<int, string>
 */
function mrText(array $months): array
{
    $text = [];
    foreach ($months as $key => $month) {
        $text[$key] = $month->format('Y-m');
    }

    return $text;
}

it('gives the months an adjustment took as a list, from its first to its last', function (): void {
    $months = MonthRange::monthsBetween(CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-08-31'));

    // Keyed from 0, not by where they were among the charge's months.
    expect(mrText(MonthRange::taken($months, CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-06-01'))))->toBe([0 => '2026-05', 1 => '2026-06'])
        ->and(mrText(MonthRange::taken($months, CarbonImmutable::parse('2026-07-01'))))->toBe([0 => '2026-07', 1 => '2026-08'])
        ->and(mrText(MonthRange::taken($months, null, CarbonImmutable::parse('2026-04-01'))))->toBe(['2026-03', '2026-04']);
});

/**
 * The runs of $months as "Y-m+months".
 *
 * @param  list<CarbonImmutable>  $months
 * @param  array<string, string>  $alike
 * @return list<string>
 */
function mrRuns(array $months, array $alike): array
{
    return array_map(fn (MonthRange $run): string => $run->first->format('Y-m').'+'.$run->months, MonthRange::runs($months, $alike));
}

it('ends a run at a gap and where a month\'s value differs from the month before\'s (phase C review I2)', function (): void {
    $months = array_map(fn (string $day): CarbonImmutable => CarbonImmutable::parse($day), ['2026-03-01', '2026-04-01', '2026-05-01', '2026-07-01', '2026-08-01']);

    expect(mrRuns($months, []))->toBe(['2026-03+3', '2026-07+2'])
        // May's price differs: April's run ends; July and August alike, though August's equals March's.
        ->and(mrRuns($months, ['2026-03-01' => 'a', '2026-04-01' => 'a', '2026-05-01' => 'b', '2026-07-01' => 'b', '2026-08-01' => 'a']))
        ->toBe(['2026-03+2', '2026-05+1', '2026-07+1', '2026-08+1'])
        // A month with no value is one with the empty value.
        ->and(mrRuns($months, ['2026-04-01' => '', '2026-05-01' => 'x']))->toBe(['2026-03+2', '2026-05+1', '2026-07+2']);
});
