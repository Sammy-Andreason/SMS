<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\PromoteYear;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * 2026 (current) with V-A, V-B and IV-A; 2027 with VI-A, VI-B.
 *
 * @return array{y26: AcademicYear, y27: AcademicYear, six: SchoolClass, va: Section, vb: Section, iva: Section, via: Section, vib: Section}
 */
function promotionSetup(): array
{
    $y26 = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $y27 = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $four = SchoolClass::factory()->create(['name' => 'IV', 'position' => 6]);
    $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $section = fn (AcademicYear $y, SchoolClass $c, string $name): Section => Section::factory()->create(['academic_year_id' => $y->id, 'class_id' => $c->id, 'name' => $name]);

    return [
        'y26' => $y26, 'y27' => $y27, 'six' => $six,
        'va' => $section($y26, $five, 'A'), 'vb' => $section($y26, $five, 'B'), 'iva' => $section($y26, $four, 'A'),
        'via' => $section($y27, $six, 'A'), 'vib' => $section($y27, $six, 'B'),
    ];
}

function enrolIn(Section $section, string $on = '2026-03-01'): Student
{
    $student = Student::factory()->create();
    app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse($on));

    return $student;
}

function enrolmentOf(Student $student, AcademicYear $year): ?Enrolment
{
    return Enrolment::query()->where('student_id', $student->id)->where('academic_year_id', $year->id)->first();
}

/**
 * @param  array{va: Section, vb: Section, via: Section, vib: Section}  $s
 * @return array<string, string>
 */
function promotionMap(array $s): array
{
    return [$s['va']->id => $s['via']->id, $s['vb']->id => $s['vib']->id];
}

it('promotes mapped sections and keeps last year intact', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $inA = enrolIn($s['va']);
        $inB = enrolIn($s['vb']);
        $moved = enrolIn($s['va']);
        app(ChangeSection::class)->handle(enrolmentOf($moved, $s['y26']) ?? throw new LogicException, $s['vb'], CarbonImmutable::parse('2026-07-01'));
        $left = enrolIn($s['va']);
        $leftEnrolment = enrolmentOf($left, $s['y26']) ?? throw new LogicException;
        $leftEnrolment->forceFill(['status' => EnrolmentStatus::Left, 'left_on' => '2026-05-31'])->save();
        $unmapped = enrolIn($s['iva']);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s)))->toBe(3);

        foreach ([[$inA, $s['via']], [$inB, $s['vib']], [$moved, $s['vib']]] as [$student, $target]) {
            $old = enrolmentOf($student, $s['y26']);
            $new = enrolmentOf($student, $s['y27']);
            expect($old?->status)->toBe(EnrolmentStatus::Completed)
                ->and($old?->left_on?->toDateString())->toBe('2026-12-15')
                ->and($old?->placements()->whereNull('ends_on')->exists())->toBeFalse()
                ->and($old?->placements()->orderByDesc('starts_on')->first()?->ends_on?->toDateString())->toBe('2026-12-15')
                ->and($new?->status)->toBe(EnrolmentStatus::Active)
                ->and($new?->class_id)->toBe($s['six']->id)
                ->and($new?->joined_on->toDateString())->toBe('2027-03-01')
                ->and($new?->currentPlacement?->section_id)->toBe($target->id)
                ->and($new?->currentPlacement?->starts_on->toDateString())->toBe('2027-03-01');
        }

        // Last year's history stays true: the mid-year move keeps both placements.
        $movedOld = Enrolment::query()->where('student_id', $moved->id)->where('academic_year_id', $s['y26']->id)->firstOrFail();
        expect(EnrolmentPlacement::query()->where('enrolment_id', $movedOld->id)->orderBy('starts_on')->get()
            ->map(fn (EnrolmentPlacement $p): array => [$p->section_id, $p->starts_on->toDateString(), $p->ends_on?->toDateString()])->all())
            ->toBe([[$s['va']->id, '2026-03-01', '2026-06-30'], [$s['vb']->id, '2026-07-01', '2026-12-15']]);

        // A student who left, and one in an unmapped section, are not promoted.
        expect(enrolmentOf($left, $s['y27']))->toBeNull()
            ->and($leftEnrolment->refresh()->status)->toBe(EnrolmentStatus::Left)
            ->and(enrolmentOf($unmapped, $s['y27']))->toBeNull()
            ->and(enrolmentOf($unmapped, $s['y26'])?->status)->toBe(EnrolmentStatus::Active);

        // Running it again promotes nobody.
        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s)))->toBe(0);
    });
});

it('skips excepted students', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $promoted = enrolIn($s['va']);
        $repeater = enrolIn($s['va']);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), [$repeater->id]))->toBe(1)
            ->and(enrolmentOf($promoted, $s['y27']))->not->toBeNull()
            ->and(enrolmentOf($repeater, $s['y27']))->toBeNull()
            ->and(enrolmentOf($repeater, $s['y26'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(enrolmentOf($repeater, $s['y26'])?->currentPlacement?->section_id)->toBe($s['va']->id);
    });
});

it('refuses a map whose sections are not of the two years, before any write', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        $student = enrolIn($s['va']);

        foreach ([
            [$s['via']->id => $s['via']->id],            // key not a section of $from
            [$s['va']->id => $s['vb']->id],              // value not a section of $to
            ['not-a-uuid' => $s['via']->id],
            [$s['va']->id => '0198a000-0000-7000-8000-000000000000'],
        ] as $map) {
            $error = null;
            try {
                app(PromoteYear::class)->handle($s['y26'], $s['y27'], $map);
            } catch (FieldError $e) {
                $error = $e;
            }
            expect($error?->field)->toBe('map')
                ->and(__($error->messageKey ?? ''))->not->toBe($error?->messageKey);
        }

        expect(enrolmentOf($student, $s['y26'])?->status)->toBe(EnrolmentStatus::Active)
            ->and(enrolmentOf($student, $s['y27']))->toBeNull();
    });
});

it('treats a malformed excepted id like an unknown one', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = promotionSetup();
        enrolIn($s['va']);
        enrolIn($s['vb']);

        expect(app(PromoteYear::class)->handle($s['y26'], $s['y27'], promotionMap($s), ['x', '0198a000-0000-7000-8000-000000000000']))->toBe(2);
    });
});
