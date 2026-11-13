<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeClass;
use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * 2026 (current) with V-A, V-B and VI-A; 2027 with VI-A.
 *
 * @return array{year: AcademicYear, five: SchoolClass, six: SchoolClass, va: Section, vb: Section, via: Section, nextVia: Section}
 */
function changeClassSetup(): array
{
    $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $section = fn (AcademicYear $y, SchoolClass $c, string $name): Section => Section::factory()->create(['academic_year_id' => $y->id, 'class_id' => $c->id, 'name' => $name]);

    return [
        'year' => $year, 'five' => $five, 'six' => $six,
        'va' => $section($year, $five, 'A'), 'vb' => $section($year, $five, 'B'), 'via' => $section($year, $six, 'A'),
        'nextVia' => $section($next, $six, 'A'),
    ];
}

function changeClassRefusal(Enrolment $enrolment, Section $to): ?string
{
    try {
        app(ChangeClass::class)->handle($enrolment, $to);
    } catch (FieldError $e) {
        expect(__($e->messageKey))->not->toBe($e->messageKey);

        return $e->field.'|'.$e->messageKey;
    }

    return null;
}

/** @return list<array{0: string, 1: string, 2: string|null}> section, starts_on, ends_on */
function placementsOf(Enrolment $enrolment): array
{
    return array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get()
        ->map(fn (EnrolmentPlacement $p): array => [$p->section_id, $p->starts_on->toDateString(), $p->ends_on?->toDateString()])
        ->all());
}

it('corrects a wrong class: the enrolment moves to the class and its placement to the section', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = changeClassSetup();
        $student = Student::factory()->create();
        $enrolment = app(EnrolStudent::class)->handle($student, $s['va'], CarbonImmutable::parse('2026-03-01'));
        $enrolment->forceFill(['roll_no' => 4])->save();
        $placementId = EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->value('id');

        $returned = app(ChangeClass::class)->handle($enrolment, $s['via']);

        // What a commit would check holds: no placement is left in a section of another class.
        runDeferredChecks();

        $stored = Enrolment::query()->findOrFail($enrolment->id);
        expect($returned->id)->toBe($enrolment->id)
            ->and($returned->class_id)->toBe($s['six']->id)
            ->and($enrolment->class_id)->toBe($s['six']->id)
            ->and($stored->class_id)->toBe($s['six']->id)
            // It is a correction, not a history: the same enrolment, the same placement row, the same dates.
            ->and($stored->student_id)->toBe($student->id)
            ->and($stored->academic_year_id)->toBe($s['year']->id)
            ->and($stored->status)->toBe(EnrolmentStatus::Active)
            ->and($stored->joined_on->toDateString())->toBe('2026-03-01')
            ->and($stored->roll_no)->toBe(4)
            ->and(Enrolment::query()->count())->toBe(1)
            ->and(placementsOf($enrolment))->toBe([[$s['via']->id, '2026-03-01', null]])
            ->and(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->value('id'))->toBe($placementId);

        // A section change afterwards works in the new class.
        $viB = Section::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['six']->id, 'name' => 'B']);
        app(ChangeSection::class)->handle($enrolment, $viB, CarbonImmutable::parse('2026-06-01'));
        expect(placementsOf($enrolment))->toHaveCount(2);
    });
});

it('refuses a class correction once the enrolment has more than one placement', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = changeClassSetup();
        $enrolment = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['va'], CarbonImmutable::parse('2026-03-01'));
        app(ChangeSection::class)->handle($enrolment, $s['vb'], CarbonImmutable::parse('2026-06-15'));
        $before = placementsOf($enrolment);

        expect(changeClassRefusal($enrolment, $s['via']))->toBe('section_id|people.enrolment.class_change_many_placements')
            ->and(Enrolment::query()->findOrFail($enrolment->id)->class_id)->toBe($s['five']->id)
            ->and(placementsOf($enrolment))->toBe($before);
    });
});

it('refuses a class correction into another academic year', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = changeClassSetup();
        $enrolment = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['va'], CarbonImmutable::parse('2026-03-01'));

        expect(changeClassRefusal($enrolment, $s['nextVia']))->toBe('section_id|people.enrolment.class_change_other_year')
            ->and(Enrolment::query()->findOrFail($enrolment->id)->class_id)->toBe($s['five']->id)
            ->and(placementsOf($enrolment))->toBe([[$s['va']->id, '2026-03-01', null]]);
    });
});

it('refuses a class correction of an enrolment that is not active, is not placed, or is already there', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = changeClassSetup();

        // Decided on the row as it is now: the caller's copy still says active.
        $left = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['va'], CarbonImmutable::parse('2026-03-01'));
        Enrolment::query()->findOrFail($left->id)->forceFill(['status' => EnrolmentStatus::Left, 'left_on' => '2026-05-01'])->save();
        expect($left->status)->toBe(EnrolmentStatus::Active)
            ->and(changeClassRefusal($left, $s['via']))->toBe('section_id|people.enrolment.not_active');

        $unplaced = Enrolment::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id]);
        expect(changeClassRefusal($unplaced, $s['via']))->toBe('section_id|people.enrolment.not_placed');

        $there = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['va'], CarbonImmutable::parse('2026-03-01'));
        expect(changeClassRefusal($there, $s['va']))->toBe('section_id|people.enrolment.same_section');

        expect(Enrolment::query()->where('class_id', $s['six']->id)->count())->toBe(0);
    });
});

it('moves a student to another section of the same class as a correction (owner decision O15)', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = changeClassSetup();
        $enrolment = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['va'], CarbonImmutable::parse('2026-03-01'));

        app(ChangeClass::class)->handle($enrolment, $s['vb']);
        runDeferredChecks();

        expect(Enrolment::query()->findOrFail($enrolment->id)->class_id)->toBe($s['five']->id)
            ->and(placementsOf($enrolment))->toBe([[$s['vb']->id, '2026-03-01', null]]);
    });
});

it('refuses a class correction into a voided section', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = changeClassSetup();
        $enrolment = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['va'], CarbonImmutable::parse('2026-03-01'));
        app(VoidSection::class)->handle($s['via']);
        $stale = Section::query()->findOrFail($s['via']->id)->forceFill(['status' => 'active']);

        expect(changeClassRefusal($enrolment, $stale))->toBe('section_id|people.enrolment.section_void')
            ->and(placementsOf($enrolment))->toBe([[$s['va']->id, '2026-03-01', null]]);
    });
});
