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
