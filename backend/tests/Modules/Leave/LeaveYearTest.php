<?php

declare(strict_types=1);

use App\Modules\Leave\Support\LeaveYear;
use Carbon\CarbonImmutable;

it('puts a date in the right leave year for a January and a July start', function (string $date, int $startMonth, int $year, string $start, string $end): void {
    expect(LeaveYear::containing(CarbonImmutable::parse($date), $startMonth))->toBe($year)
        ->and(LeaveYear::start($year, $startMonth)->toDateString())->toBe($start)
        ->and(LeaveYear::end($year, $startMonth)->toDateString())->toBe($end);
})->with([
    'January start, its first day' => ['2027-01-01', 1, 2027, '2027-01-01', '2027-12-31'],
    'January start, its last day, late at night' => ['2027-12-31 23:59:59', 1, 2027, '2027-01-01', '2027-12-31'],
    'January start, the day after' => ['2028-01-01', 1, 2028, '2028-01-01', '2028-12-31'],
    'July start, the day before' => ['2027-06-30 23:59:59', 7, 2026, '2026-07-01', '2027-06-30'],
    'July start, its first day' => ['2027-07-01', 7, 2027, '2027-07-01', '2028-06-30'],
    'July start, in the spring' => ['2028-03-10', 7, 2027, '2027-07-01', '2028-06-30'],
    'December start, the day before' => ['2027-11-30', 12, 2026, '2026-12-01', '2027-11-30'],
    'December start, its first day' => ['2027-12-01', 12, 2027, '2027-12-01', '2028-11-30'],
    'March start, over a leap day' => ['2028-02-29', 3, 2027, '2027-03-01', '2028-02-29'],
]);

it('counts months left from the joining month to the year end', function (string $joined, int $year, int $startMonth, int $months): void {
    expect(LeaveYear::monthsLeft(CarbonImmutable::parse($joined), $year, $startMonth))->toBe($months);
})->with([
    'joined 15 July, January start' => ['2027-07-15', 2027, 1, 6],
    'joined on 2 January, January start: the whole of January counts' => ['2027-01-02', 2027, 1, 12],
    'joined in February' => ['2027-02-28', 2027, 1, 11],
    'joined on the last day' => ['2027-12-31', 2027, 1, 1],
    'joined in December' => ['2027-12-01', 2027, 1, 1],
    'joined 1 August, July start' => ['2027-08-01', 2027, 7, 11],
    'joined 10 June, July start: the year\'s last month' => ['2028-06-10', 2027, 7, 1],
    'joined in January, July start' => ['2028-01-31', 2027, 7, 6],
]);

it('gives 12 months to a joiner with no date or one before the year starts, and 0 after it ends', function (): void {
    expect(LeaveYear::monthsLeft(null, 2027, 1))->toBe(12)
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2027-01-01'), 2027, 1))->toBe(12)
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2026-12-31'), 2027, 1))->toBe(12)
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2019-05-04'), 2027, 7))->toBe(12)
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2027-07-01'), 2027, 7))->toBe(12)
        // A time of day changes nothing at either edge.
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2027-01-01 18:30:00'), 2027, 1))->toBe(12)
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2027-12-31 23:59:59'), 2027, 1))->toBe(1)
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2028-01-01'), 2027, 1))->toBe(0)
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2028-07-01'), 2027, 7))->toBe(0)
        ->and(LeaveYear::monthsLeft(CarbonImmutable::parse('2031-02-01'), 2027, 7))->toBe(0);
});

it('names a leave year as its people say it, and with its dates in a list (browser test M7)', function (int $year, int $startMonth, string $name, string $label): void {
    expect(LeaveYear::name($year, $startMonth))->toBe($name)
        ->and(LeaveYear::label($year, $startMonth))->toBe($label)
        ->and(LeaveYear::options([$year + 1, $year], $startMonth))->toBe([$year + 1 => LeaveYear::label($year + 1, $startMonth), $year => $label]);
})->with([
    'January start' => [2027, 1, '2027', '2027 (1 Jan 2027 to 31 Dec 2027)'],
    'December start' => [2026, 12, '2026-27', '2026-27 (1 Dec 2026 to 30 Nov 2027)'],
    'March start, over a leap day' => [2027, 3, '2027-28', '2027-28 (1 Mar 2027 to 29 Feb 2028)'],
    'July start, over a century' => [2099, 7, '2099-00', '2099-00 (1 Jul 2099 to 30 Jun 2100)'],
]);
