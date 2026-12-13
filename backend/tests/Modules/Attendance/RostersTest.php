<?php

declare(strict_types=1);

use App\Modules\Attendance\Queries\Rosters;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use Carbon\CarbonImmutable;

/**
 * An enrolment of a new student in class V of $year, placed in $section from $from to $to.
 *
 * @param  array<string, mixed>  $enrolment
 */
function placedIn(AcademicYear $year, SchoolClass $five, Section $section, string $first, ?int $rollNo, string $from, ?string $to = null, array $enrolment = []): Enrolment
{
    $student = Student::factory()->create(['first_name' => $first, 'last_name' => 'Wangmo']);
    $row = Enrolment::factory()->create([
        'student_id' => $student->id, 'academic_year_id' => $year->id, 'class_id' => $five->id, 'roll_no' => $rollNo, ...$enrolment,
    ]);
    EnrolmentPlacement::factory()->create(['enrolment_id' => $row->id, 'section_id' => $section->id, 'starts_on' => $from, 'ends_on' => $to]);

    return $row;
}

/** @return list<string> the roster's student first names, in its order */
function rosterNames(Section $section, string $date): array
{
    return array_values(app(Rosters::class)->forSection($section, CarbonImmutable::parse($date))
        ->map(fn (Enrolment $enrolment): string => $enrolment->student->first_name)->all());
}

it('builds the roster for a date from the placements in force that day', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $fiveA = sectionIn($year, $five, 'A');
        $fiveB = sectionIn($year, $five, 'B');

        placedIn($year, $five, $fiveA, 'Tashi', 2, '2026-03-01');
        placedIn($year, $five, $fiveA, 'Choki', 1, '2026-03-01');
        // No roll number: after the numbered ones, by name.
        placedIn($year, $five, $fiveA, 'Zeko', null, '2026-03-01');
        placedIn($year, $five, $fiveA, 'Bumpa', null, '2026-03-01');
        // Joined late, on 10 May.
        $late = placedIn($year, $five, $fiveA, 'Late', 5, '2026-05-10');
        // Moved from A to B on 6 May.
        $moved = placedIn($year, $five, $fiveA, 'Moved', 3, '2026-03-01', '2026-05-05');
        EnrolmentPlacement::factory()->create(['enrolment_id' => $moved->id, 'section_id' => $fiveB->id, 'starts_on' => '2026-05-06']);
        // Left on 4 May: placed through that day, not after it.
        $left = placedIn($year, $five, $fiveA, 'Left', 4, '2026-03-01', '2026-05-04', ['status' => EnrolmentStatus::Left, 'left_on' => '2026-05-04']);

        expect(rosterNames($fiveA, '2026-05-04'))->toBe(['Choki', 'Tashi', 'Moved', 'Left', 'Bumpa', 'Zeko'])
            ->and(rosterNames($fiveA, '2026-05-06'))->toBe(['Choki', 'Tashi', 'Bumpa', 'Zeko'])
            ->and(rosterNames($fiveA, '2026-05-10'))->toBe(['Choki', 'Tashi', 'Late', 'Bumpa', 'Zeko'])
            ->and(rosterNames($fiveB, '2026-05-05'))->toBe([])
            ->and(rosterNames($fiveB, '2026-05-06'))->toBe(['Moved']);

        $rosters = app(Rosters::class);
        $day = fn (string $date): CarbonImmutable => CarbonImmutable::parse($date);
        expect($rosters->isPlaced($moved->id, $fiveA->id, $day('2026-05-05')))->toBeTrue()
            ->and($rosters->isPlaced($moved->id, $fiveA->id, $day('2026-05-06')))->toBeFalse()
            ->and($rosters->isPlaced($moved->id, $fiveB->id, $day('2026-05-06')))->toBeTrue()
            ->and($rosters->isPlaced($late->id, $fiveA->id, $day('2026-05-09')))->toBeFalse()
            ->and($rosters->isPlaced($late->id, $fiveA->id, $day('2026-05-10')))->toBeTrue()
            ->and($rosters->isPlaced($left->id, $fiveA->id, $day('2026-05-04')))->toBeTrue()
            ->and($rosters->isPlaced($left->id, $fiveA->id, $day('2026-05-05')))->toBeFalse()
            ->and($rosters->isPlaced('01900000-0000-7000-8000-000000000000', $fiveA->id, $day('2026-05-05')))->toBeFalse();
    });
});

it('leaves out void enrolments', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $fiveA = sectionIn($year, $five, 'A');

        placedIn($year, $five, $fiveA, 'Kept', 1, '2026-03-01');
        $void = placedIn($year, $five, $fiveA, 'Mistake', 2, '2026-03-01', null, ['status' => EnrolmentStatus::Void]);

        expect(rosterNames($fiveA, '2026-05-04'))->toBe(['Kept'])
            ->and(app(Rosters::class)->isPlaced($void->id, $fiveA->id, CarbonImmutable::parse('2026-05-04')))->toBeFalse();
    });
});
