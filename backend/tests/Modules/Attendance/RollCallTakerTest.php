<?php

declare(strict_types=1);

use App\Modules\Attendance\Contracts\RollCallTakers;
use App\Modules\Attendance\Queries\RollCallTaker;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\Role;
use Carbon\CarbonImmutable;

/**
 * A staff member holding the built-in $role in the current school.
 *
 * @param  array<string, mixed>  $attributes
 */
function staffWithRole(string $name, Role $role, array $attributes = []): Staff
{
    $staff = Staff::factory()->create(['name' => $name, ...$attributes]);
    StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);

    return $staff;
}

/**
 * A section of class V in $year, with $facilitator as its class facilitator (or none).
 *
 * @param  array<string, mixed>  $attributes
 */
function rollCallSection(AcademicYear $year, SchoolClass $five, string $name, ?Staff $facilitator = null, array $attributes = []): Section
{
    return Section::factory()->create([
        'academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => $name,
        'class_facilitator_staff_id' => $facilitator?->id, ...$attributes,
    ]);
}

/**
 * @param  iterable<Section>  $sections
 * @return list<string>
 */
function sectionIds(iterable $sections): array
{
    $ids = [];
    foreach ($sections as $section) {
        $ids[] = $section->id;
    }

    return $ids;
}

function rollCallDay(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-05-04');
}

it('answers the class facilitator', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        staffWithRole('Deki', Role::Principal);
        $karma = staffWithRole('Karma', Role::Facilitator);
        $section = rollCallSection($year, $five, 'A', $karma);

        expect(app(RollCallTaker::class)->forSection($section, rollCallDay()))->toBe($karma->id);
    });
});

it('answers the principal when the section has no class facilitator', function (): void {
    [$a, $b] = twoSchools();

    // Another school's principal, earlier by name, is never chosen.
    inSchool($b, fn () => staffWithRole('Aum', Role::Principal));

    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $sonam = staffWithRole('Sonam', Role::Principal);
        $deki = staffWithRole('Deki', Role::Principal);
        // An archived principal, first by name, is passed over (S41: the first not-archived principal by name).
        staffWithRole('Ap', Role::Principal, ['archived_at' => now()]);
        // A staff member who is not a principal is never the stand-in.
        staffWithRole('Bumthap', Role::SchoolAdmin);
        $section = rollCallSection($year, $five, 'A');

        expect(app(RollCallTaker::class)->forSection($section, rollCallDay()))->toBe($deki->id)
            ->and($sonam->id)->not->toBe($deki->id);

        // An archived class facilitator still named on the section does not take it (S140): the principal does.
        $gone = staffWithRole('Ugyen', Role::Facilitator, ['archived_at' => now()]);
        $left = rollCallSection($year, $five, 'B', $gone);

        expect(app(RollCallTaker::class)->forSection($left, rollCallDay()))->toBe($deki->id);
    });
});

it('answers null when there is neither', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        staffWithRole('Ap', Role::Principal, ['archived_at' => now()]);
        $section = rollCallSection($year, $five, 'A');

        expect(app(RollCallTaker::class)->forSection($section, rollCallDay()))->toBeNull()
            ->and(app(RollCallTaker::class)->sectionsFor(Staff::query()->firstOrFail()->id, rollCallDay()))->toHaveCount(0);
    });
});

it('lists the sections a facilitator takes roll call for, current year only, not void', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $closed = AcademicYear::factory()->closed()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
        staffWithRole('Deki', Role::Principal);
        $karma = staffWithRole('Karma', Role::Facilitator);
        $pema = staffWithRole('Pema', Role::Facilitator);

        $sixA = rollCallSection($year, $six, 'A', $karma);
        $fiveB = rollCallSection($year, $five, 'B', $karma);
        rollCallSection($year, $five, 'C', $pema);
        rollCallSection($closed, $five, 'A', $karma);
        rollCallSection($year, $five, 'D', $karma, ['status' => SectionStatus::Void]);

        // In the classes' order, then by section name.
        expect(sectionIds(app(RollCallTaker::class)->sectionsFor($karma->id, rollCallDay())))->toBe([$fiveB->id, $sixA->id]);
    });
});

it('lists every section without a class facilitator for the principal', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $deki = staffWithRole('Deki', Role::Principal);
        $sonam = staffWithRole('Sonam', Role::Principal);
        $karma = staffWithRole('Karma', Role::Facilitator);
        $gone = staffWithRole('Ugyen', Role::Facilitator, ['archived_at' => now()]);

        $fiveA = rollCallSection($year, $five, 'A');
        rollCallSection($year, $five, 'B', $karma);
        $fiveC = rollCallSection($year, $five, 'C', $gone);
        rollCallSection($year, $five, 'D', null, ['status' => SectionStatus::Void]);

        $taker = app(RollCallTaker::class);
        expect(sectionIds($taker->sectionsFor($deki->id, rollCallDay())))->toBe([$fiveA->id, $fiveC->id])
            // The second principal by name stands in for none.
            ->and($taker->sectionsFor($sonam->id, rollCallDay()))->toHaveCount(0);

        // The principal who is also a section's class facilitator takes it as its facilitator.
        $fiveE = rollCallSection($year, $five, 'E', $deki);
        expect(sectionIds($taker->sectionsFor($deki->id, rollCallDay())))->toBe([$fiveA->id, $fiveC->id, $fiveE->id]);
    });
});

it('answers the same through the RollCallTakers contract, by section and staff ids', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        ['year' => $year, 'five' => $five] = yearAndClassV();
        $deki = staffWithRole('Deki', Role::Principal);
        $karma = staffWithRole('Karma', Role::Facilitator);
        $fiveA = rollCallSection($year, $five, 'A', $karma);
        $fiveB = rollCallSection($year, $five, 'B');

        $takers = app(RollCallTakers::class);
        expect($takers->takerOf($fiveA->id, rollCallDay()))->toBe($karma->id)
            ->and($takers->takerOf($fiveB->id, rollCallDay()))->toBe($deki->id)
            // An unknown section has no taker.
            ->and($takers->takerOf('01900000-0000-7000-8000-000000000000', rollCallDay()))->toBeNull()
            ->and($takers->sectionIdsOf($karma->id, rollCallDay()))->toBe([$fiveA->id])
            ->and($takers->sectionIdsOf($deki->id, rollCallDay()))->toBe([$fiveB->id]);
    });
});
