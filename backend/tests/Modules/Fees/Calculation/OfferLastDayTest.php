<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\OfferLastDay;
use Carbon\CarbonImmutable;

/*
 * A school's fixed last day to earn a discount (`fees.plan_discount.last_day`, `MM-DD`) in one academic year: the
 * first such day on or after the year's first day.
 */

it('gives the first day of that month and day on or after the year\'s first day, as a calendar day', function (string $monthDay, string $yearStartsOn, string $expected): void {
    $day = OfferLastDay::inYear($monthDay, CarbonImmutable::parse($yearStartsOn));

    expect($day->toIso8601String())->toBe($expected.'T00:00:00+00:00');
})->with([
    'the pilot: 31 March of a year from 1 March' => ['03-31', '2026-03-01', '2026-03-31'],
    'the year\'s first day itself' => ['03-01', '2026-03-01', '2026-03-01'],
    'a day before the year starts falls in the next calendar year' => ['02-28', '2026-03-01', '2027-02-28'],
    'the day before the first day is the year\'s last' => ['03-14', '2026-03-15', '2027-03-14'],
    'a year that starts in January' => ['12-05', '2027-01-01', '2027-12-05'],
    'the school\'s midnight, which is the evening before in UTC, is still its own day' => ['03-31', '2026-03-01T00:00:00+06:00', '2026-03-31'],
    'a first day at the end of its day' => ['03-01', '2026-03-01 23:59:59', '2026-03-01'],
]);
