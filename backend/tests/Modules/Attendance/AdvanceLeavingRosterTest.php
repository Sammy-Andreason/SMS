<?php

declare(strict_types=1);

use App\Modules\Attendance\Queries\Rosters;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/*
 * Attendance and a leaving day recorded in advance (the accountant, 2026-12-21). No attendance code changed: a roll
 * call reads who is placed in the section on the day (Rosters, which the sync's one write path asks before it takes a
 * mark: ApplySyncBatch, RejectionCode::EnrolmentNotInSection), and it takes no mark for a day after today. So the
 * student is on the roster up to and including the leaving day, and on none after: by then the day has passed, and
 * entering the school has ended their placement on it.
 */
it('keeps a student on the roll call up to and including the leaving day, and off it from the next day', function (): void {
    [$school] = twoSchools();
    Carbon::setTestNow(CarbonImmutable::parse('2026-09-10 12:00:00', 'Asia/Thimphu'));

    [$section, $enrolment] = inSchool($school, function (): array {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $section = sectionIn($year, $five, 'A');
        $student = Student::factory()->create();
        $enrolment = app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse('2026-03-01'));
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-18'], $student);

        return [$section, $enrolment];
    });
    $placed = fn (string $day): array => inSchool($school, fn (): array => [
        app(Rosters::class)->isPlaced($enrolment->id, $section->id, CarbonImmutable::parse($day)),
        app(Rosters::class)->forSection($section, CarbonImmutable::parse($day))->pluck('id')->all() === [$enrolment->id],
    ]);

    // While the day is to come they are on today's roster like anyone.
    expect($placed('2026-09-10'))->toBe([true, true]);

    // On the leaving day itself they are still marked.
    Carbon::setTestNow(CarbonImmutable::parse('2026-09-18 08:00:00', 'Asia/Thimphu'));
    expect($placed('2026-09-18'))->toBe([true, true]);

    // The next morning: not on that day's roster, nor on any later one; the days they attended stay theirs.
    Carbon::setTestNow(CarbonImmutable::parse('2026-09-19 08:00:00', 'Asia/Thimphu'));
    expect($placed('2026-09-19'))->toBe([false, false])
        ->and($placed('2026-09-18'))->toBe([true, true])
        ->and($placed('2026-09-10'))->toBe([true, true]);
});
