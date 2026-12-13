<?php

declare(strict_types=1);

use App\Modules\Attendance\Contracts\RollCallStatus;
use App\Modules\Attendance\Contracts\SectionRollCall;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Queries\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceReporting as R;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves;

it('counts present, absent, leave and left early for a student over a month', function (): void {
    $f = S::school();
    R::rollCalls($f['school'], $f['karma'], $f['a'], R::april(), [
        '2026-04-07' => [[$f['tashi'], 'absent']],
        '2026-04-08' => [[$f['tashi'], 'absent']],
        '2026-04-09' => [[$f['tashi'], 'leave']],
    ], ['2026-04-14' => [[$f['tashi'], 3]]]);

    $expected = ['school_days' => 22, 'present' => 19, 'absent' => 2, 'leave' => 1, 'left_early' => 1, 'no_roll_call' => 0, 'percent_present' => 86.4];

    expect(R::counts(R::student($f['school'], $f['tashi'], ReportPeriod::fromMonth('2026-04'))))->toBe($expected)
        ->and(R::counts(R::student($f['school'], $f['tashi'], ReportPeriod::fromRange(CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-04-30')))))->toBe($expected)
        ->and(R::counts(R::student($f['school'], $f['choki'], ReportPeriod::fromMonth('2026-04'))))
        ->toBe(['school_days' => 22, 'present' => 22, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 100.0])
        // One day: the left-early day is a present day.
        ->and(R::counts(R::student($f['school'], $f['tashi'], ReportPeriod::fromDay(CarbonImmutable::parse('2026-04-14')))))
        ->toBe(['school_days' => 1, 'present' => 1, 'absent' => 0, 'leave' => 0, 'left_early' => 1, 'no_roll_call' => 0, 'percent_present' => 100.0]);
});

it('counts only days the student was placed in the section', function (): void {
    // Review Focus 3: Sonam moved from A to B on 15 April, Dorji joined A on 20 April, Kinley left A after 9 April.
    $f = S::school();
    $sonam = R::placed($f['school'], $f['a'], 'Sonam', 4, '2026-03-01', '2026-04-14');
    R::moveTo($f['school'], $sonam, $f['b'], '2026-04-15');
    $dorji = R::placed($f['school'], $f['a'], 'Dorji', 5, '2026-04-20');
    $kinley = R::placed($f['school'], $f['a'], 'Kinley', 6, '2026-03-01', '2026-04-09');
    R::rollCalls($f['school'], $f['karma'], $f['a'], R::april(), ['2026-04-07' => [[$sonam, 'absent']]]);
    R::rollCalls($f['school'], $f['pema'], $f['b'], R::april(), ['2026-04-16' => [[$sonam, 'absent']]]);

    $month = ReportPeriod::fromMonth('2026-04');
    $a = R::section($f['school'], $f['a'], $month);
    $b = R::section($f['school'], $f['b'], $month);

    expect(array_column($a['rows'], 'name'))->toBe(['Choki Wangmo', 'Tashi Wangmo', 'Zeko Wangmo', 'Sonam Wangmo', 'Dorji Wangmo', 'Kinley Wangmo'])
        ->and(R::counts(R::row($a, $sonam)))->toBe(['school_days' => 10, 'present' => 9, 'absent' => 1, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 90.0])
        ->and(R::counts(R::row($a, $dorji)))->toBe(['school_days' => 9, 'present' => 9, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 100.0])
        ->and(R::counts(R::row($a, $kinley)))->toBe(['school_days' => 7, 'present' => 7, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 100.0])
        ->and(array_column($b['rows'], 'name'))->toBe(['Sonam Wangmo'])
        ->and(R::counts(R::row($b, $sonam)))->toBe(['school_days' => 12, 'present' => 11, 'absent' => 1, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 91.7])
        // Sonam's own report covers both sections.
        ->and(R::counts(R::student($f['school'], $sonam, $month)))->toBe(['school_days' => 22, 'present' => 20, 'absent' => 2, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 90.9])
        // Dorji, on a day before he joined: nothing.
        ->and(R::counts(R::student($f['school'], $dorji, ReportPeriod::fromDay(CarbonImmutable::parse('2026-04-15')))))
        ->toBe(['school_days' => 0, 'present' => 0, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 0.0]);
});

it('stops counting a day once a closure covers it, keeping the marks', function (): void {
    // Review Focus 5: roll call taken on 7 April, a holiday entered for that day afterwards.
    $f = S::school();
    $ids = R::rollCalls($f['school'], $f['karma'], $f['a'], R::april(), ['2026-04-07' => [[$f['tashi'], 'absent']]]);
    $month = ReportPeriod::fromMonth('2026-04');
    expect(R::counts(R::student($f['school'], $f['tashi'], $month))['absent'])->toBe(1);

    ChildLeaves::holiday($f['school'], '2026-04-07');

    expect(R::counts(R::student($f['school'], $f['tashi'], $month)))
        ->toBe(['school_days' => 21, 'present' => 21, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 100.0])
        ->and(R::counts(R::student($f['school'], $f['tashi'], ReportPeriod::fromDay(CarbonImmutable::parse('2026-04-07')))))
        ->toBe(['school_days' => 0, 'present' => 0, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 0.0])
        ->and(R::section($f['school'], $f['a'], $month)['percent_present'])->toBe(100.0)
        // The marks are kept.
        ->and(inSchool($f['school'], fn () => AttendanceMark::query()->where('session_id', $ids['2026-04-07'])->count()))->toBe(3)
        ->and(S::markIn($f['school'], $ids['2026-04-07'], $f['tashi'])->status->value)->toBe('absent');
});

it('reports school days without a roll call separately', function (): void {
    $f = S::school();
    $days = array_values(array_diff(R::april(), ['2026-04-21', '2026-04-22']));
    R::rollCalls($f['school'], $f['karma'], $f['a'], $days, ['2026-04-23' => [[$f['zeko'], 'absent']]]);

    expect(R::counts(R::student($f['school'], $f['zeko'], ReportPeriod::fromMonth('2026-04'))))
        ->toBe(['school_days' => 22, 'present' => 19, 'absent' => 1, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 2, 'percent_present' => 86.4])
        ->and(R::counts(R::student($f['school'], $f['zeko'], ReportPeriod::fromDay(CarbonImmutable::parse('2026-04-21')))))
        ->toBe(['school_days' => 1, 'present' => 0, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 1, 'percent_present' => 0.0]);
});

it('computes the class percentage out of school days placed', function (): void {
    $f = S::school();
    $dorji = R::placed($f['school'], $f['a'], 'Dorji', 5, '2026-04-20');
    $days = array_values(array_diff(R::april(), ['2026-04-30']));
    R::rollCalls($f['school'], $f['karma'], $f['a'], $days, [
        '2026-04-07' => [[$f['tashi'], 'absent']],
        '2026-04-08' => [[$f['tashi'], 'leave']],
    ]);

    // Present 21 + 19 + 21 + 8 = 69, out of 22 + 22 + 22 + 9 = 75 school days placed (30 April had no roll call).
    $report = R::section($f['school'], $f['a'], ReportPeriod::fromMonth('2026-04'));
    expect($report['percent_present'])->toBe(92.0)
        ->and(array_sum(array_column($report['rows'], 'school_days')))->toBe(75)
        ->and(array_sum(array_column($report['rows'], 'no_roll_call')))->toBe(4)
        ->and(R::row($report, $dorji)['percent_present'])->toBe(88.9)
        ->and(R::section($f['school'], $f['a'], ReportPeriod::fromRange(CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-04-30')))['percent_present'])->toBe(92.0)
        // A day with nobody placed on a school day: none.
        ->and(R::section($f['school'], $f['b'], ReportPeriod::fromMonth('2026-04')))->toBe(['rows' => [], 'percent_present' => 0.0]);
});

it('answers missingOn, forDay and studentCounts through the RollCallStatus contract', function (): void {
    Queue::fake();
    $f = S::school();
    $pemaStaff = ActsInSchool::staffOf($f['school'], 'pema@example.com');
    R::rollCalls($f['school'], $f['karma'], $f['a'], [S::TODAY], [S::TODAY => [[$f['tashi'], 'absent'], [$f['zeko'], 'leave']]]);
    $session = inSchool($f['school'], fn (): AttendanceSession => AttendanceSession::query()->where('section_id', $f['a']->id)->sole());

    [$missing, $day, $counts] = inSchool($f['school'], function (): array {
        $status = app(RollCallStatus::class);

        return [
            $status->missingOn(CarbonImmutable::parse(S::TODAY)),
            $status->forDay(CarbonImmutable::parse(S::TODAY)),
            $status->studentCounts(CarbonImmutable::parse(S::TODAY)),
        ];
    });
    ChildLeaves::holiday($f['school'], '2026-05-07');
    [$holiday, $saturday, $holidayCounts] = inSchool($f['school'], function (): array {
        $status = app(RollCallStatus::class);

        return [
            $status->missingOn(CarbonImmutable::parse('2026-05-07')),
            $status->missingOn(CarbonImmutable::parse('2026-05-09')),
            $status->studentCounts(CarbonImmutable::parse('2026-05-07')),
        ];
    });

    expect($missing)->toBe([$f['b']->id])
        ->and($day)->toEqual([
            new SectionRollCall($f['a']->id, $f['karmaStaff']->id, true, CarbonImmutable::parse($session->completed_at), $f['karmaStaff']->id),
            new SectionRollCall($f['b']->id, $pemaStaff->id, false, null, null),
        ])
        ->and($counts)->toBe(['present' => 1, 'absent' => 1, 'leave' => 1])
        // Not a school day: nothing is missing, and nothing counts.
        ->and($holiday)->toBe([])
        ->and($saturday)->toBe([])
        ->and($holidayCounts)->toBe(['present' => 0, 'absent' => 0, 'leave' => 0]);
});
