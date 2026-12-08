<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\ClassesOn;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;

/*
 * The class each student was in on a day (ClassesOn; plan G5, the fees outstanding as of a day; Phase G review M-8):
 * the enrolment joined latest on or before it, a void one never; between two joined on one day, the one made last.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('between two enrolments joined on one day, takes the one made last, whichever order they were made in', function (): void {
    ActsInSchool::as(School::factory()->create());
    $classA = SchoolClass::factory()->create(['name' => 'Class A', 'position' => 1]);
    $classB = SchoolClass::factory()->create(['name' => 'Class B', 'position' => 2]);
    $years = [
        AcademicYear::factory()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']),
        // Years never overlap; a second year's enrolment dated on the first's day stands in for two made one day.
        AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']),
    ];
    $pema = Student::factory()->create();
    $karma = Student::factory()->create();
    $at = CarbonImmutable::parse('2026-03-01 09:00:00');
    // Pema: Class A first, then Class B the same day; Karma the other way round. One a second, in turn.
    foreach ([[$pema, $classA, 0], [$karma, $classB, 0], [$pema, $classB, 1], [$karma, $classA, 1]] as $i => [$student, $class, $year]) {
        Carbon::setTestNow($at->addSeconds($i));
        Enrolment::factory()->create(['student_id' => $student->id, 'academic_year_id' => $years[$year]->id, 'class_id' => $class->id, 'joined_on' => '2026-03-01']);
    }

    $classes = ClassesOn::of([$pema->id, $karma->id], CarbonImmutable::parse('2026-06-30'));

    expect([$classes[$pema->id]['name'], $classes[$karma->id]['name']])->toBe(['Class B', 'Class A']);
});
