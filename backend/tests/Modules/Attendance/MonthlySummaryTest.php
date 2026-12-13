<?php

declare(strict_types=1);

use App\Modules\Attendance\Actions\DecideHeldEvent;
use App\Modules\Attendance\Actions\RebuildMonthlySummaries;
use App\Modules\Attendance\LeaveStatus;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Models\MonthlySummary;
use App\Modules\Attendance\Queries\ReportPeriod;
use App\Modules\Attendance\ReviewDecision;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceReporting as R;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves;

/**
 * April and early May in V A and V B, with a bit of everything: absences, leave, a left-early day, a day with no roll
 * call, Sonam moving from A to B on 15 April, Dorji joining A on 20 April and a holiday entered on 7 April after its
 * roll call. Returns S::school() plus sonam and dorji.
 *
 * @return array{school: School, year: AcademicYear, a: Section, b: Section, karma: User, pema: User, choki: Enrolment, tashi: Enrolment, zeko: Enrolment, sonam: Enrolment, dorji: Enrolment}
 */
function summaryWorld(): array
{
    Queue::fake();
    $s = S::school();
    $sonam = R::placed($s['school'], $s['a'], 'Sonam', 4, '2026-03-01', '2026-04-14');
    R::moveTo($s['school'], $sonam, $s['b'], '2026-04-15');
    $f = [
        'school' => $s['school'], 'year' => $s['year'], 'a' => $s['a'], 'b' => $s['b'], 'karma' => $s['karma'], 'pema' => $s['pema'],
        'choki' => $s['choki'], 'tashi' => $s['tashi'], 'zeko' => $s['zeko'], 'sonam' => $sonam,
        'dorji' => R::placed($s['school'], $s['a'], 'Dorji', 5, '2026-04-20'),
    ];

    $aDays = array_values(array_diff([...R::april(), '2026-05-04', '2026-05-05', S::TODAY], ['2026-04-22']));
    R::rollCalls($f['school'], $f['karma'], $f['a'], $aDays, [
        '2026-04-07' => [[$f['tashi'], 'absent'], [$f['sonam'], 'absent']],
        '2026-04-13' => [[$f['tashi'], 'leave']],
        '2026-04-27' => [[$f['dorji'], 'absent'], [$f['zeko'], 'leave']],
        '2026-05-05' => [[$f['choki'], 'absent']],
    ], ['2026-04-14' => [[$f['tashi'], 2]], '2026-05-04' => [[$f['zeko'], 5]]]);
    R::rollCalls($f['school'], $f['pema'], $f['b'], R::april(), ['2026-04-16' => [[$f['sonam'], 'absent']]], ['2026-04-28' => [[$f['sonam'], 1]]]);
    ChildLeaves::holiday($f['school'], '2026-04-07');

    return $f;
}

it('reads the same month from summaries and from marks', function (): void {
    $f = summaryWorld();
    $month = ReportPeriod::fromMonth('2026-04');
    $range = ReportPeriod::fromRange(CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-04-30'));
    $year = inSchool($f['school'], fn (): ReportPeriod => ReportPeriod::fromAcademicYear($f['year']));
    $yearRange = ReportPeriod::fromRange(CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-12-15'));
    $may = ReportPeriod::fromMonth('2026-05');
    $mayRange = ReportPeriod::fromRange(CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'));

    foreach (['choki', 'tashi', 'zeko', 'sonam', 'dorji'] as $name) {
        expect(R::student($f['school'], $f[$name], $month))->toBe(R::student($f['school'], $f[$name], $range), $name)
            ->and(R::student($f['school'], $f[$name], $year))->toBe(R::student($f['school'], $f[$name], $yearRange), $name)
            ->and(R::student($f['school'], $f[$name], $may))->toBe(R::student($f['school'], $f[$name], $mayRange), $name);
    }
    foreach (['a', 'b'] as $section) {
        expect(R::section($f['school'], $f[$section], $month))->toBe(R::section($f['school'], $f[$section], $range), $section)
            ->and(R::section($f['school'], $f[$section], $year))->toBe(R::section($f['school'], $f[$section], $yearRange), $section);
    }

    // And the numbers themselves: the holiday's absences are gone, Sonam's B day is not in A, 22 April had no roll call.
    expect(R::counts(R::student($f['school'], $f['tashi'], $month)))
        ->toBe(['school_days' => 21, 'present' => 19, 'absent' => 0, 'leave' => 1, 'left_early' => 1, 'no_roll_call' => 1, 'percent_present' => 90.5])
        ->and(R::counts(R::row(R::section($f['school'], $f['a'], $month), $f['sonam'])))
        ->toBe(['school_days' => 9, 'present' => 9, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 100.0])
        ->and(R::counts(R::student($f['school'], $f['sonam'], $month)))
        ->toBe(['school_days' => 21, 'present' => 20, 'absent' => 1, 'leave' => 0, 'left_early' => 1, 'no_roll_call' => 0, 'percent_present' => 95.2])
        // The year counts only up to today: 22 school days of March (no roll call), 21 of April, 4 of May.
        ->and(R::counts(R::student($f['school'], $f['choki'], $year)))
        ->toBe(['school_days' => 47, 'present' => 22, 'absent' => 1, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 24, 'percent_present' => 46.8]);
});

it('rebuilds summaries equal to the incremental ones', function (): void {
    $f = summaryWorld();
    $incremental = R::summaries($f['school']);
    expect($incremental)->not->toBeEmpty()
        ->and(R::summaryOf($f['school'], $f['tashi'], '2026-04'))->toBe([19, 1, 1, 1])
        ->and(R::summaryOf($f['school'], $f['zeko'], '2026-05'))->toBe([3, 0, 0, 1]);

    inSchool($f['school'], fn () => MonthlySummary::query()->delete());
    $pending = http()->artisan('attendance:rebuild-summaries', ['--school' => $f['school']->slug]);
    expect($pending)->toBeInstanceOf(PendingCommand::class);
    if ($pending instanceof PendingCommand) {
        $pending->assertSuccessful()->run();
    }
    expect(R::summaries($f['school']))->toBe($incremental);

    // A stale row is put right, and a key with no marks left has no row.
    inSchool($f['school'], function () use ($f): void {
        MonthlySummary::query()->where('enrolment_id', $f['tashi']->id)->first()?->forceFill(['days_present' => 99])->save();
        MonthlySummary::factory()->create(['enrolment_id' => $f['choki']->id, 'month' => '2026-02-01', 'days_present' => 5]);
        app(RebuildMonthlySummaries::class)->forKeys([
            ['enrolment_id' => $f['tashi']->id, 'month' => '2026-04'],
            ['enrolment_id' => $f['choki']->id, 'month' => '2026-02'],
        ]);
    });
    expect(R::summaries($f['school']))->toBe($incremental);

    inSchool($f['school'], fn () => app(RebuildMonthlySummaries::class)->all());
    expect(R::summaries($f['school']))->toBe($incremental);
});

it('refreshes the summary when an accepted held event changes a mark', function (): void {
    $f = S::school();
    // Friday 24 April's roll call, made on Monday 27 April with Tashi absent.
    Carbon::setTestNow('2026-04-27 04:00:00');
    $ids = R::rollCalls($f['school'], $f['karma'], $f['a'], ['2026-04-24'], ['2026-04-24' => [[$f['tashi'], 'absent']]]);
    Carbon::setTestNow(S::NOW);
    expect(R::summaryOf($f['school'], $f['tashi'], '2026-04'))->toBe([0, 1, 0, 0]);

    // On 6 May, more than the window back: held, and the summary is unchanged.
    $held = S::id();
    $answer = S::answer(S::push($f['school'], $f['karma'], S::body([], [S::mark($held, $ids['2026-04-24'], $f['tashi'], 'present', '2026-04-24T03:00:00Z')])), $held);
    expect($answer['outcome'])->toBe('held_for_review')
        ->and(R::summaryOf($f['school'], $f['tashi'], '2026-04'))->toBe([0, 1, 0, 0]);

    Auth::forgetGuards();
    Auth::shouldUse('web');
    ActsInSchool::signedIn($f['school'], $f['deki']);
    app(DecideHeldEvent::class)->handle(AttendanceMarkEvent::query()->findOrFail($held), ReviewDecision::Accepted);
    ActsInSchool::none();

    expect(R::summaryOf($f['school'], $f['tashi'], '2026-04'))->toBe([1, 0, 0, 0])
        ->and(R::summaryOf($f['school'], $f['choki'], '2026-04'))->toBe([1, 0, 0, 0]);
});

it('counts the default present and leave marks of a new morning session in the summary', function (): void {
    Queue::fake();
    $f = S::school();
    inSchool($f['school'], fn () => ChildLeaveRequest::factory()->create([
        'student_id' => $f['zeko']->student_id, 'section_id' => $f['a']->id, 'asked_by_guardian_id' => Guardian::factory(),
        'first_day' => S::TODAY, 'last_day' => S::TODAY, 'status' => LeaveStatus::Accepted,
        'answered_by_staff_id' => $f['karmaStaff']->id, 'answered_at' => now(),
    ]));

    // A morning session with no events: every mark is a default.
    S::push($f['school'], $f['karma'], S::body([S::morning(S::id(), $f['a'])], []))->assertOk();

    expect(R::summaryOf($f['school'], $f['choki'], '2026-05'))->toBe([1, 0, 0, 0])
        ->and(R::summaryOf($f['school'], $f['tashi'], '2026-05'))->toBe([1, 0, 0, 0])
        ->and(R::summaryOf($f['school'], $f['zeko'], '2026-05'))->toBe([0, 0, 1, 0])
        ->and(R::counts(R::student($f['school'], $f['zeko'], ReportPeriod::fromMonth('2026-05'))))
        ->toBe(['school_days' => 4, 'present' => 0, 'absent' => 0, 'leave' => 1, 'left_early' => 0, 'no_roll_call' => 3, 'percent_present' => 0.0]);
});
