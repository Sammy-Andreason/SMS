<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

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

        expectViolation(fn () => Enrolment::factory()->create(['student_id' => $first->student_id, 'academic_year_id' => $first->academic_year_id]), 'enrolments_one_per_student_year');
    });
});

it('refuses to enrol a student who has left', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $student = Student::factory()->create();
        // The caller's copy is stale: the student was marked as left after it was loaded.
        Student::query()->findOrFail($student->id)->forceFill(['status' => StudentStatus::Left])->save();

        $error = null;
        try {
            app(EnrolStudent::class)->handle($student, $s['a']);
        } catch (FieldError $e) {
            $error = $e;
        }

        expect($error?->field)->toBe('student_id')
            ->and($error?->messageKey)->toBe('people.enrolment.student_left')
            ->and(__('people.enrolment.student_left'))->not->toBe('people.enrolment.student_left')
            ->and(Enrolment::query()->count())->toBe(0);
    });
});

it('rejects an enrolment that ends before it starts, or whose status and leaving date disagree, at the database', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $enrolment = fn (EnrolmentStatus $status, ?string $leftOn): Closure => fn () => Enrolment::factory()->create([
            'academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id, 'joined_on' => '2026-03-10', 'status' => $status, 'left_on' => $leftOn,
        ]);

        expectViolation($enrolment(EnrolmentStatus::Left, '2026-03-09'), 'enrolments_dates_check');
        // Active with a leaving date; left, or completed, without one.
        expectViolation($enrolment(EnrolmentStatus::Active, '2026-06-01'), 'enrolments_status_left_on_check');
        expectViolation($enrolment(EnrolmentStatus::Left, null), 'enrolments_status_left_on_check');
        expectViolation($enrolment(EnrolmentStatus::Completed, null), 'enrolments_status_left_on_check');

        // The same day is a real one-day enrolment.
        expect($enrolment(EnrolmentStatus::Left, '2026-03-10')()->exists)->toBeTrue();
    });
});

it('rejects a change of an enrolment\'s student or academic year at the database', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $enrolment = Enrolment::factory()->create();
        $load = fn (): Enrolment => Enrolment::query()->findOrFail($enrolment->id);

        expectViolation(fn () => $load()->forceFill(['student_id' => Student::factory()->create()->id])->save(), 'enrolments_immutable');
        expectViolation(fn () => $load()->forceFill(['academic_year_id' => AcademicYear::factory()->create()->id])->save(), 'enrolments_immutable');

        // Everything else on the row still changes.
        $load()->forceFill(['roll_no' => 12])->save();
        expect($load()->roll_no)->toBe(12);
    });
});

it('rejects, at commit, a raw change of an enrolment\'s class that leaves its placement in the old class', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $placed = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['a'], CarbonImmutable::parse('2026-03-01'));

        expectViolation(fn () => Enrolment::query()->findOrFail($placed->id)->forceFill(['class_id' => $six->id])->save(), 'enrolments_matching_placements', atCommit: true);
        expect(Enrolment::query()->findOrFail($placed->id)->class_id)->toBe($s['five']->id);

        // With no placement to contradict, the class of an enrolment may be corrected.
        $unplaced = Enrolment::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id]);
        $unplaced->forceFill(['class_id' => $six->id])->save();
        runDeferredChecks();
        expect(Enrolment::query()->findOrFail($unplaced->id)->class_id)->toBe($six->id);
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

        // A section of another class, a date on or before the open placement's start, or a date outside the
        // enrolment's academic year, is refused before any write.
        $six = Section::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => SchoolClass::factory()->create()->id]);
        foreach ([[$six, '2026-08-01', 'section_id'], [$s['a'], '2026-06-15', 'on'], [$s['a'], '2026-05-01', 'on'], [$s['a'], '2026-12-16', 'on'], [$s['a'], '2027-01-10', 'on']] as [$to, $on, $field]) {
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

it('decides a section change on the enrolment as it is now, not as the caller loaded it', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $stale = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['a'], CarbonImmutable::parse('2026-03-01'));
        // Since the caller loaded it, the enrolment was closed (its placement is still open: the state a
        // half-finished leaving, or a racing one, shows).
        Enrolment::query()->findOrFail($stale->id)->forceFill(['status' => EnrolmentStatus::Left, 'left_on' => '2026-04-30'])->save();
        expect($stale->status)->toBe(EnrolmentStatus::Active);

        $error = null;
        try {
            app(ChangeSection::class)->handle($stale, $s['b'], CarbonImmutable::parse('2026-06-15'));
        } catch (FieldError $e) {
            $error = $e;
        }

        expect($error?->messageKey)->toBe('people.enrolment.not_placed')
            ->and(placementDates($stale))->toBe([[$s['a']->id, '2026-03-01', null]]);
    });
});

it('rejects overlapping placements at the database', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $enrolment = Enrolment::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id, 'joined_on' => '2026-03-01']);
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['a']->id, 'starts_on' => '2026-03-01', 'ends_on' => '2026-06-30']);

        // Overlaps the closed one.
        expectViolation(fn () => EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['b']->id, 'starts_on' => '2026-06-30']), 'enrolment_placements_no_overlap');

        // A second open placement. Two open ranges of one enrolment always overlap, so the overlap constraint is
        // the one that answers; the one-open index states the same rule on its own (ARCHITECTURE 3.11) and is
        // pinned by the catalogue check below, since no write can reach it alone.
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['b']->id, 'starts_on' => '2026-07-01']);
        expectViolation(fn () => EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['a']->id, 'starts_on' => '2026-09-01']), 'enrolment_placements_no_overlap');
        expect(dbStrings("select indexdef from pg_indexes where indexname = 'enrolment_placements_one_open'"))
            ->toBe(['CREATE UNIQUE INDEX enrolment_placements_one_open ON public.enrolment_placements USING btree (school_id, enrolment_id) WHERE (ends_on IS NULL)']);

        // A placement cannot end before it starts.
        expectViolation(fn () => EnrolmentPlacement::factory()->create(['enrolment_id' => Enrolment::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id])->id, 'section_id' => $s['a']->id, 'starts_on' => '2026-05-02', 'ends_on' => '2026-05-01']), 'enrolment_placements_dates_check');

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
            expectViolation(fn () => EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $section->id, 'starts_on' => '2026-03-01']), 'enrolment_placements_matching_section');
        }

        // An update is checked too.
        $placement = EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $s['a']->id, 'starts_on' => '2026-03-01']);
        expectViolation(fn () => $placement->forceFill(['section_id' => $otherYear->id])->save(), 'enrolment_placements_matching_section');
    });
});

it('rejects an enrolment pointing at another school\'s student', function (): void {
    [$a, $b] = twoSchools();

    $foreign = inSchool($b, fn (): Student => Student::factory()->create());

    inSchool($a, function () use ($foreign): void {
        expectViolation(fn () => Enrolment::factory()->create(['student_id' => $foreign->id]), 'enrolments_school_id_student_id_foreign');
    });
});

it('voids an enrolment as an audited update: the row stays and its open placement ends on the void date', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $enrolment = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['a'], CarbonImmutable::parse('2026-03-01'));
        app(ChangeSection::class)->handle($enrolment, $s['b'], CarbonImmutable::parse('2026-06-15'));

        // 19:30 UTC on the 9th is already the 10th in Thimphu.
        Carbon::setTestNow('2026-07-09 19:30:00');
        app(VoidEnrolment::class)->handle($enrolment);

        $stored = Enrolment::query()->findOrFail($enrolment->id);
        expect($stored->status)->toBe(EnrolmentStatus::Void)
            ->and($enrolment->status)->toBe(EnrolmentStatus::Void)
            ->and($stored->left_on)->toBeNull()
            ->and(placementDates($enrolment))->toBe([[$s['a']->id, '2026-03-01', '2026-06-14'], [$s['b']->id, '2026-06-15', '2026-07-10']])
            ->and(dbStrings("select action from audit_events where subject_id = ? and action like 'people.enrolment.%' order by action", [$enrolment->id]))
            ->toBe(['people.enrolment.created', 'people.enrolment.updated']);

        // Voiding it again changes nothing.
        app(VoidEnrolment::class)->handle($stored);
        expect(placementDates($enrolment)[1][2])->toBe('2026-07-10');
    });
});

it('ends the open placement of a voided enrolment no earlier than the placement starts', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $enrolment = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['a'], CarbonImmutable::parse('2026-05-01'));

        app(VoidEnrolment::class)->handle($enrolment, CarbonImmutable::parse('2026-04-01'));

        expect(placementDates($enrolment))->toBe([[$s['a']->id, '2026-05-01', '2026-05-01']]);
    });
});

it('lets a student be enrolled again in a year whose enrolment was voided, and never takes the void one as current', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $student = Student::factory()->create();
        $mistake = app(EnrolStudent::class)->handle($student, $s['a'], CarbonImmutable::parse('2026-03-01'));
        app(VoidEnrolment::class)->handle($mistake, CarbonImmutable::parse('2026-03-01'));

        expect($student->currentEnrolment()->first())->toBeNull();

        $right = app(EnrolStudent::class)->handle($student, $s['b'], CarbonImmutable::parse('2026-03-02'));

        expect($student->currentEnrolment()->first()?->id)->toBe($right->id)
            ->and(Enrolment::query()->where('student_id', $student->id)->count())->toBe(2)
            // One enrolment per student and year still holds among those that are not void.
            ->and(refusedWith(fn () => app(EnrolStudent::class)->handle($student, $s['a'], CarbonImmutable::parse('2026-03-03'))))->toBe('section_id|people.enrolment.already_enrolled');
    });
});

it('counts only enrolments that are not void towards one per student and year at the database, and lets void keep a leaving date or none', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $student = Student::factory()->create();
        $row = fn (EnrolmentStatus $status, ?string $leftOn = null): Enrolment => Enrolment::factory()->create([
            'student_id' => $student->id, 'academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id, 'status' => $status, 'left_on' => $leftOn,
        ]);

        $row(EnrolmentStatus::Void);
        $row(EnrolmentStatus::Void, '2026-04-01');
        $row(EnrolmentStatus::Active);
        expectViolation(fn () => $row(EnrolmentStatus::Left, '2026-04-01'), 'enrolments_one_per_student_year');
        expect(Enrolment::query()->where('student_id', $student->id)->count())->toBe(3);
    });
});

it('keeps a voided enrolment\'s student, year and placements tied to it at the database', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $enrolment = app(EnrolStudent::class)->handle(Student::factory()->create(), $s['a'], CarbonImmutable::parse('2026-03-01'));
        app(VoidEnrolment::class)->handle($enrolment, CarbonImmutable::parse('2026-03-05'));
        $load = fn (): Enrolment => Enrolment::query()->findOrFail($enrolment->id);

        expectViolation(fn () => $load()->forceFill(['student_id' => Student::factory()->create()->id])->save(), 'enrolments_immutable');
        expectViolation(fn () => $load()->forceFill(['class_id' => $six->id])->save(), 'enrolments_matching_placements', atCommit: true);
    });
});

it('refuses to enrol into, or change section into, a voided section', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolmentSetup();
        $c = Section::factory()->create(['academic_year_id' => $s['year']->id, 'class_id' => $s['five']->id, 'name' => 'C']);
        app(VoidSection::class)->handle($c);
        $student = Student::factory()->create();

        // Decided on the section as stored, not on the caller's copy.
        $stale = Section::query()->findOrFail($c->id)->forceFill(['status' => 'active']);

        expect(refusedWith(fn () => app(EnrolStudent::class)->handle($student, $stale, CarbonImmutable::parse('2026-03-01'))))->toBe('section_id|people.enrolment.section_void')
            ->and(Enrolment::query()->where('student_id', $student->id)->exists())->toBeFalse();

        $enrolment = app(EnrolStudent::class)->handle($student, $s['a'], CarbonImmutable::parse('2026-03-01'));
        expect(refusedWith(fn () => app(ChangeSection::class)->handle($enrolment, $stale, CarbonImmutable::parse('2026-06-15'))))->toBe('section_id|people.enrolment.section_void')
            ->and(placementDates($enrolment))->toBe([[$s['a']->id, '2026-03-01', null]]);
    });
});
