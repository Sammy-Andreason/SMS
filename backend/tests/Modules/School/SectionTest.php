<?php

declare(strict_types=1);

use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Staff;
use App\Modules\School\Actions\CopySectionsForward;
use App\Modules\School\Actions\SaveSection;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;

it('keeps 5A of 2026 and 5A of 2027 as different rows with their own class facilitator', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $class = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $y26 = AcademicYear::factory()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $y27 = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $karma = Staff::factory()->create();
        $sonam = Staff::factory()->create();

        $s26 = Section::factory()->create(['academic_year_id' => $y26->id, 'class_id' => $class->id, 'name' => 'A', 'class_facilitator_staff_id' => $karma->id]);
        $s27 = Section::factory()->create(['academic_year_id' => $y27->id, 'class_id' => $class->id, 'name' => 'A', 'class_facilitator_staff_id' => $sonam->id]);

        expect($s26->id)->not->toBe($s27->id)
            ->and($s26->refresh()->class_facilitator_staff_id)->toBe($karma->id)
            ->and($s27->refresh()->class_facilitator_staff_id)->toBe($sonam->id);

        // The same name twice in one class and year is refused.
        expectViolation(fn () => Section::factory()->create(['academic_year_id' => $y26->id, 'class_id' => $class->id, 'name' => 'A']), 'sections_unique_name');
    });
});

it('rejects a class facilitator from another school', function (): void {
    [$a, $b] = twoSchools();

    $foreign = inSchool($b, fn (): Staff => Staff::factory()->create());

    inSchool($a, function () use ($foreign): void {
        expectViolation(fn () => Section::factory()->create(['class_facilitator_staff_id' => $foreign->id]), 'sections_school_id_class_facilitator_staff_id_foreign');

        // The Action answers the same refusal as a field error.
        $error = null;
        try {
            app(SaveSection::class)->handle(['academic_year_id' => AcademicYear::factory()->create()->id, 'class_id' => SchoolClass::factory()->create()->id, 'name' => 'A', 'class_facilitator_staff_id' => $foreign->id]);
        } catch (FieldError $e) {
            $error = $e;
        }
        expect($error?->field)->toBe('class_facilitator_staff_id');
    });
});

it('copies sections forward without duplicating existing ones', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $old = SchoolClass::factory()->create(['name' => 'Old', 'position' => 20, 'archived_at' => '2026-01-01 00:00:00']);
        $y26 = AcademicYear::factory()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $y27 = AcademicYear::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $karma = Staff::factory()->create();

        Section::factory()->create(['academic_year_id' => $y26->id, 'class_id' => $five->id, 'name' => 'A', 'class_facilitator_staff_id' => $karma->id]);
        Section::factory()->create(['academic_year_id' => $y26->id, 'class_id' => $five->id, 'name' => 'B']);
        Section::factory()->create(['academic_year_id' => $y26->id, 'class_id' => $six->id, 'name' => 'A']);
        Section::factory()->create(['academic_year_id' => $y26->id, 'class_id' => $old->id, 'name' => 'A']);
        // Already there in the new year: not duplicated, and left as it is.
        Section::factory()->create(['academic_year_id' => $y27->id, 'class_id' => $five->id, 'name' => 'B']);

        expect(app(CopySectionsForward::class)->handle($y26, $y27))->toBe(2)
            ->and(Section::query()->where('academic_year_id', $y27->id)->count())->toBe(3)
            ->and(Section::query()->where('academic_year_id', $y27->id)->where('class_id', $five->id)->where('name', 'A')->value('class_facilitator_staff_id'))->toBe($karma->id)
            ->and(Section::query()->where('academic_year_id', $y27->id)->where('class_id', $old->id)->exists())->toBeFalse();

        // Running it again creates nothing.
        expect(app(CopySectionsForward::class)->handle($y26, $y27))->toBe(0);
    });
});

/**
 * @param  array<string, mixed>  $data
 */
function sectionFieldError(array $data, string $yearId, string $classId): ?string
{
    try {
        app(SaveSection::class)->handle(array_merge(['name' => 'A', 'academic_year_id' => $yearId, 'class_id' => $classId], $data));
    } catch (FieldError $e) {
        return $e->field.'|'.$e->messageKey;
    }

    return null;
}

it('refuses malformed and other-school ids with the same field error as an unknown one', function (): void {
    [$a, $b] = twoSchools();

    // Real rows of another school: they must answer exactly like an id that exists nowhere.
    $foreign = inSchool($b, fn (): array => [
        'academic_year_id' => AcademicYear::factory()->create()->id,
        'class_id' => SchoolClass::factory()->create()->id,
        'class_facilitator_staff_id' => Staff::factory()->create()->id,
    ]);

    inSchool($a, function () use ($foreign): void {
        $yearId = AcademicYear::factory()->create()->id;
        $classId = SchoolClass::factory()->create()->id;
        $unknown = '0198a000-0000-7000-8000-000000000000';

        foreach (['academic_year_id' => 'school.section.year_invalid', 'class_id' => 'school.section.class_invalid', 'class_facilitator_staff_id' => 'school.section.facilitator_invalid'] as $key => $message) {
            expect(sectionFieldError([$key => 'x'], $yearId, $classId))->toBe("{$key}|{$message}")
                ->and(sectionFieldError([$key => $unknown], $yearId, $classId))->toBe("{$key}|{$message}")
                ->and(sectionFieldError([$key => $foreign[$key]], $yearId, $classId))->toBe("{$key}|{$message}");
        }

        expect(Section::query()->count())->toBe(0);
    });
});

it('refuses to move a section to another year or class', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $section = Section::factory()->create(['name' => 'A']);
        $otherYear = AcademicYear::factory()->create()->id;
        $otherClass = SchoolClass::factory()->create()->id;

        foreach ([['academic_year_id', $otherYear, 'school.section.year_fixed'], ['class_id', $otherClass, 'school.section.class_fixed']] as [$field, $value, $message]) {
            $error = null;
            try {
                app(SaveSection::class)->handle([$field => $value, 'name' => 'B'], $section);
            } catch (FieldError $e) {
                $error = $e;
            }
            expect($error?->field)->toBe($field)
                ->and($error?->messageKey)->toBe($message)
                ->and(__($message))->not->toBe($message);
        }

        $stored = Section::query()->findOrFail($section->id);
        expect($stored->academic_year_id)->toBe($section->academic_year_id)
            ->and($stored->class_id)->toBe($section->class_id)
            ->and($stored->name)->toBe('A');

        // Sending the year and class it already has is not a change; the rest of the save goes through.
        app(SaveSection::class)->handle(['academic_year_id' => $section->academic_year_id, 'class_id' => $section->class_id, 'name' => 'B'], $section);
        expect(Section::query()->findOrFail($section->id)->name)->toBe('B');

        // The database refuses it too, whoever writes.
        expectViolation(fn () => Section::query()->findOrFail($section->id)->forceFill(['academic_year_id' => $otherYear])->save(), 'sections_immutable');
        expectViolation(fn () => Section::query()->findOrFail($section->id)->forceFill(['class_id' => $otherClass])->save(), 'sections_immutable');
    });
});

it('names the right field when a foreign key of sections refuses the write', function (): void {
    $field = fn (?string $constraint): ?string => SaveSection::fieldErrorFor($constraint)?->field;

    expect($field('sections_school_id_class_facilitator_staff_id_foreign'))->toBe('class_facilitator_staff_id')
        ->and($field('sections_school_id_academic_year_id_foreign'))->toBe('academic_year_id')
        ->and($field('sections_school_id_class_id_foreign'))->toBe('class_id')
        ->and($field('sections_school_id_foreign'))->toBeNull()
        ->and($field(null))->toBeNull();
});

it('refuses a section name longer than 255 characters', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        expect(sectionFieldError(['name' => str_repeat('a', 256)], AcademicYear::factory()->create()->id, SchoolClass::factory()->create()->id))
            ->toBe('name|school.section.name_required');
    });
});

it('voids a section that no enrolment is placed in, as an audited update that keeps the row', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $section = Section::factory()->create(['name' => 'A']);
        expect($section->refresh()->status)->toBe(SectionStatus::Active);

        app(VoidSection::class)->handle($section);

        expect(Section::query()->findOrFail($section->id)->status)->toBe(SectionStatus::Void)
            ->and($section->status)->toBe(SectionStatus::Void)
            ->and(dbStrings('select action from audit_events where subject_id = ? order by action', [$section->id]))
            ->toBe(['school.section.created', 'school.section.updated']);

        // Voiding it again changes nothing.
        app(VoidSection::class)->handle($section);
        expect(dbStrings('select action from audit_events where subject_id = ?', [$section->id]))->toHaveCount(2);
    });
});

it('refuses to void a section an enrolment is placed in, unless that enrolment is void', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $section = Section::factory()->create(['name' => 'A']);
        $enrolment = Enrolment::factory()->create(['academic_year_id' => $section->academic_year_id, 'class_id' => $section->class_id]);
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $section->id, 'starts_on' => $enrolment->joined_on->toDateString(), 'ends_on' => $enrolment->joined_on->toDateString()]);

        // An ended placement still counts: the enrolment was in this section.
        expect(refusedWith(fn () => app(VoidSection::class)->handle($section)))->toBe('section_id|school.section.in_use')
            ->and(Section::query()->findOrFail($section->id)->status)->toBe(SectionStatus::Active);

        app(VoidEnrolment::class)->handle($enrolment);

        expect(refusedWith(fn () => app(VoidSection::class)->handle($section)))->toBeNull()
            ->and(Section::query()->findOrFail($section->id)->status)->toBe(SectionStatus::Void);
    });
});

it('refuses to edit a voided section, and lets its name be used again', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $section = Section::factory()->create(['name' => 'A']);
        app(VoidSection::class)->handle($section);

        // Decided on the section as stored, not on the caller's copy.
        $stale = Section::query()->findOrFail($section->id)->setRawAttributes(['status' => 'active'] + Section::query()->findOrFail($section->id)->getAttributes());
        expect(refusedWith(fn () => app(SaveSection::class)->handle(['name' => 'B'], $stale)))->toBe('section_id|school.section.void')
            ->and(Section::query()->findOrFail($section->id)->name)->toBe('A');

        // A mistaken section is voided and created again (ARCHITECTURE 3.4): the name is free once it is void.
        $again = app(SaveSection::class)->handle(['academic_year_id' => $section->academic_year_id, 'class_id' => $section->class_id, 'name' => 'A']);
        expect($again->id)->not->toBe($section->id)
            ->and(Section::query()->where('name', 'A')->count())->toBe(2);
    });
});

it('does not copy a voided section forward, and does not count one as already there', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $y26 = AcademicYear::factory()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $y27 = AcademicYear::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);

        Section::factory()->create(['academic_year_id' => $y26->id, 'class_id' => $five->id, 'name' => 'A']);
        app(VoidSection::class)->handle(Section::factory()->create(['academic_year_id' => $y26->id, 'class_id' => $five->id, 'name' => 'Z']));
        app(VoidSection::class)->handle(Section::factory()->create(['academic_year_id' => $y27->id, 'class_id' => $five->id, 'name' => 'A']));

        expect(app(CopySectionsForward::class)->handle($y26, $y27))->toBe(1)
            ->and(Section::query()->where('academic_year_id', $y27->id)->where('status', SectionStatus::Active)->pluck('name')->all())->toBe(['A'])
            ->and(Section::query()->where('name', 'Z')->count())->toBe(1);
    });
});
