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
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\StaffBoard;

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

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

/**
 * StaffBoard's school (Karma's casual leave approved for Wednesday 10 to Friday 12 March 2027, Pema the principal,
 * the clock at Wednesday 10 March) with class V's sections of 2027: A with Karma as its class facilitator, B with
 * Tshering.
 *
 * @return array{StaffBoard, Section, Section}
 */
function leaveRollCall(): array
{
    $board = StaffBoard::school();

    [$fiveA, $fiveB] = inSchool($board->leave->school, function () use ($board): array {
        $year = AcademicYear::query()->where('name', '2027')->sole();
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);

        return [rollCallSection($year, $five, 'A', $board->leave->karmaStaff), rollCallSection($year, $five, 'B', $board->tshering)];
    });

    return [$board, $fiveA, $fiveB];
}

/** Who takes $section's roll call on $day, through RollCallTaker and through the RollCallTakers contract alike. */
function takerOn(StaffBoard $board, Section $section, string $day): ?string
{
    return inSchool($board->leave->school, function () use ($section, $day): ?string {
        $date = CarbonImmutable::parse($day);
        $taker = app(RollCallTaker::class)->forSection($section, $date);
        expect(app(RollCallTakers::class)->takerOf($section->id, $date))->toBe($taker);

        return $taker;
    });
}

/**
 * The sections $staff takes roll call for on $day, through RollCallTaker and through the RollCallTakers contract alike.
 *
 * @return list<string>
 */
function sectionsOn(StaffBoard $board, Staff $staff, string $day): array
{
    return inSchool($board->leave->school, function () use ($staff, $day): array {
        $date = CarbonImmutable::parse($day);
        $ids = sectionIds(app(RollCallTaker::class)->sectionsFor($staff->id, $date));
        expect(app(RollCallTakers::class)->sectionIdsOf($staff->id, $date))->toBe($ids);

        return $ids;
    });
}

it('hands a section to the principal on a day its class facilitator is on approved leave', function (): void {
    [$board, $fiveA, $fiveB] = leaveRollCall();
    $pema = $board->leave->principalStaff->id;

    // Today, and a day of the leave still to come (a child's leave asked for it goes to whoever stands in).
    expect(takerOn($board, $fiveA, '2027-03-10'))->toBe($pema)
        ->and(takerOn($board, $fiveA, '2027-03-11'))->toBe($pema)
        // Tshering's section stays with Tshering.
        ->and(takerOn($board, $fiveB, '2027-03-10'))->toBe($board->tshering->id);
});

it('gives it back the day after the leave ends', function (): void {
    [$board, $fiveA] = leaveRollCall();
    $karma = $board->leave->karmaStaff->id;

    expect(takerOn($board, $fiveA, '2027-03-09'))->toBe($karma)
        ->and(takerOn($board, $fiveA, '2027-03-12'))->toBe($board->leave->principalStaff->id)
        ->and(takerOn($board, $fiveA, '2027-03-13'))->toBe($karma)
        ->and(takerOn($board, $fiveA, '2027-03-15'))->toBe($karma);
});

it('leaves the facilitator\'s sections out of sectionsFor while away, and the principal\'s list gains them', function (): void {
    [$board, $fiveA, $fiveB] = leaveRollCall();
    $leave = $board->leave;

    expect(sectionsOn($board, $leave->karmaStaff, '2027-03-10'))->toBe([])
        ->and(sectionsOn($board, $leave->principalStaff, '2027-03-10'))->toBe([$fiveA->id])
        ->and(sectionsOn($board, $board->tshering, '2027-03-10'))->toBe([$fiveB->id])
        // Back after the leave.
        ->and(sectionsOn($board, $leave->karmaStaff, '2027-03-15'))->toBe([$fiveA->id])
        ->and(sectionsOn($board, $leave->principalStaff, '2027-03-15'))->toBe([]);
});

it('keeps the class facilitator for a half-day leave', function (): void {
    [$board, $fiveA] = leaveRollCall();
    $leave = $board->leave;

    // Monday 15 March: Karma asks for half the day and Pema approves it that morning, which writes today's leave mark.
    Carbon::setTestNow('2027-03-15 02:00:00');
    $half = $leave->approve($leave->principal, $leave->ask($leave->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15', 'half_day' => true]));

    expect($half->half_day)->toBeTrue()
        ->and(takerOn($board, $fiveA, '2027-03-15'))->toBe($leave->karmaStaff->id)
        ->and(sectionsOn($board, $leave->karmaStaff, '2027-03-15'))->toBe([$fiveA->id])
        ->and(sectionsOn($board, $leave->principalStaff, '2027-03-15'))->toBe([]);
});
