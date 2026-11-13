<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A current 2026 year with class V, sections A and B, in the current school.
 *
 * @return array{year: AcademicYear, five: SchoolClass, a: Section, b: Section}
 */
function enrolmentSetup(): array
{
    $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);

    return [
        'year' => $year,
        'five' => $five,
        'a' => Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A']),
        'b' => Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'B']),
    ];
}

/** @return list<array{0: string, 1: string, 2: string|null}> */
function placementDates(Enrolment $enrolment): array
{
    return array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get()
        ->map(fn (EnrolmentPlacement $p): array => [$p->section_id, $p->starts_on->toDateString(), $p->ends_on?->toDateString()])
        ->all());
}

it('enrols a student and finds the current enrolment and placement', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $student = Student::factory()->create();

        Carbon::setTestNow('2026-03-02 03:00:00');
        $enrolment = app(EnrolStudent::class)->handle($student, $s['a']);

        expect($enrolment->academic_year_id)->toBe($s['year']->id)
            ->and($enrolment->class_id)->toBe($s['five']->id)
            ->and($enrolment->status)->toBe(EnrolmentStatus::Active)
            ->and($enrolment->joined_on->toDateString())->toBe('2026-03-02')
            ->and($student->currentEnrolment?->id)->toBe($enrolment->id)
            ->and($enrolment->currentPlacement?->section_id)->toBe($s['a']->id)
            ->and($enrolment->currentPlacement?->starts_on->toDateString())->toBe('2026-03-02');

        // An enrolment in a year that is not current is not the current one.
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $other = Student::factory()->create();
        app(EnrolStudent::class)->handle($other, Section::factory()->create(['academic_year_id' => $next->id, 'class_id' => $s['five']->id]), CarbonImmutable::parse('2027-03-01'));
        expect($other->currentEnrolment()->first())->toBeNull();

        // Enrolling the same student in the same year again is refused.
        expect(fn () => app(EnrolStudent::class)->handle($student, $s['b']))->toThrow(DomainException::class);
        expect(Enrolment::query()->where('student_id', $student->id)->count())->toBe(1);
    });
});

it('refuses a second enrolment for the same student and year at the database', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $first = Enrolment::factory()->create();

        expect(fn () => DB::transaction(fn () => Enrolment::factory()->create(['student_id' => $first->student_id, 'academic_year_id' => $first->academic_year_id])))
            ->toThrow(QueryException::class);
    });
});

it('changes section mid-year as a dated placement under the same enrolment', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $enrolment = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['a'], CarbonImmutable::parse('2026-03-01'));
        $before = Enrolment::query()->findOrFail($enrolment->id)->getAttributes();

        $placement = app(ChangeSection::class)->handle($enrolment, $s['b'], CarbonImmutable::parse('2026-06-15'));

        expect($placement->section_id)->toBe($s['b']->id)
            ->and(placementDates($enrolment))->toBe([[$s['a']->id, '2026-03-01', '2026-06-14'], [$s['b']->id, '2026-06-15', null]])
            ->and($enrolment->refresh()->currentPlacement?->id)->toBe($placement->id)
            ->and(Enrolment::query()->findOrFail($enrolment->id)->getAttributes())->toBe($before)
            ->and(Enrolment::query()->count())->toBe(1);

        // A section of another class, or a date on or before the open placement's start, is refused before any write.
        $six = Section::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => SchoolClass::factory()->create()->id]);
        foreach ([[$six, '2026-08-01', 'section_id'], [$s['a'], '2026-06-15', 'on'], [$s['a'], '2026-05-01', 'on']] as [$to, $on, $field]) {
            $error = null;
            try {
                app(ChangeSection::class)->handle($enrolment, $to, CarbonImmutable::parse($on));
            } catch (FieldError $e) {
                $error = $e;
            }
            expect($error?->field)->toBe($field)
                ->and(__($error->messageKey ?? ''))->not->toBe($error?->messageKey);
        }
        expect(placementDates($enrolment))->toHaveCount(2);
    });
});

it('rejects overlapping placements at the database', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $enrolment = Enrolment::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id, 'joined_on' => '2026-03-01']);
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['a']->id, 'starts_on' => '2026-03-01', 'ends_on' => '2026-06-30']);

        // Overlaps the closed one.
        expect(fn () => DB::transaction(fn () => EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['b']->id, 'starts_on' => '2026-06-30'])))
            ->toThrow(QueryException::class);

        // Two open placements are refused (one open placement per enrolment), even apart from the overlap.
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['b']->id, 'starts_on' => '2026-07-01']);
        expect(fn () => DB::transaction(fn () => EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['a']->id, 'starts_on' => '2026-09-01'])))
            ->toThrow(QueryException::class);

        // Another enrolment's placements do not collide with this one's.
        $other = Enrolment::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id]);
        expect(EnrolmentPlacement::factory()->create(['enrolment_id' => $other->id, 'section_id' => $s['a']->id, 'starts_on' => '2026-03-01'])->exists)->toBeTrue();
    });
});

it('rejects a placement in a section of another year or class at the database', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $enrolment = Enrolment::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id]);
        $otherClass = Section::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => SchoolClass::factory()->create()->id]);
        $otherYear = Section::factory()->create(['class_id' => $s['five']->id]);

        foreach ([$otherClass, $otherYear] as $section) {
            expect(fn () => DB::transaction(fn () => EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $section->id, 'starts_on' => '2026-03-01'])))
                ->toThrow(QueryException::class, 'enrolment_placements_matching_section');
        }

        // An update is checked too.
        $placement = EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['a']->id, 'starts_on' => '2026-03-01']);
        expect(fn () => DB::transaction(fn () => $placement->forceFill(['section_id' => $otherYear->id])->save()))
            ->toThrow(QueryException::class, 'enrolment_placements_matching_section');
    });
});

it('rejects an enrolment pointing at another school\'s student', function (): void {
    [$a, $b] = twoSchools();

    $foreign = inSchool($b, fn (): Student => Student::factory()->create());

    inSchool($a, function () use ($foreign): void {
        expect(fn () => DB::transaction(fn () => Enrolment::factory()->create(['student_id' => $foreign->id])))
            ->toThrow(QueryException::class, 'foreign key');
    });
});
