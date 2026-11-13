<?php

declare(strict_types=1);

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Actions\MakeYearCurrent;
use App\Modules\School\Actions\ReopenYear;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;

it('makes a year current and closes the previous one', function (): void {
    [$a] = twoSchools();

    [$old, $next] = inSchool($a, fn (): array => [
        AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']),
        AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']),
    ]);

    inSchool($a, fn () => app(MakeYearCurrent::class)->handle($next));

    $statuses = inSchool($a, fn (): array => AcademicYear::query()->orderBy('starts_on')->get()
        ->map(fn (AcademicYear $y): string => $y->status->value)->all());
    expect($statuses)->toBe(['closed', 'current']);

    // Already current: nothing happens.
    inSchool($a, fn () => app(MakeYearCurrent::class)->handle($next->refresh()));
    expect(inSchool($a, fn (): string => AcademicYear::query()->findOrFail($next->id)->status->value))->toBe('current');

    // A closed year cannot come back.
    $error = null;
    try {
        inSchool($a, fn () => app(MakeYearCurrent::class)->handle($old->refresh()));
    } catch (FieldError $e) {
        $error = $e;
    }
    expect($error?->field)->toBe('status')
        ->and(__($error->messageKey ?? ''))->not->toBe($error?->messageKey);
});

it('rejects two current years in one school at the database', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        AcademicYear::factory()->current()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);

        expectViolation(fn () => AcademicYear::factory()->current()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']), 'academic_years_one_current');
    });
});

it('rejects overlapping years in one school at the database', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        AcademicYear::factory()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);

        expectViolation(fn () => AcademicYear::factory()->create(['starts_on' => '2026-12-15', 'ends_on' => '2027-06-01']), 'academic_years_no_overlap');

        // Adjacent, not overlapping, is fine.
        expect(AcademicYear::factory()->create(['starts_on' => '2026-12-16', 'ends_on' => '2027-06-01'])->exists)->toBeTrue();
    });
});

it('rejects a year that does not end after it starts at the database', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        // A one-day year is the case only the CHECK refuses: an inverted range also fails inside daterange(),
        // which the exclusion constraint evaluates.
        expectViolation(fn () => AcademicYear::factory()->create(['starts_on' => '2030-01-01', 'ends_on' => '2030-01-01']), 'academic_years_dates_check');

        AcademicYear::factory()->create(['name' => 'Twice', 'starts_on' => '2031-03-01', 'ends_on' => '2031-12-15']);
        expectViolation(fn () => AcademicYear::factory()->create(['name' => 'Twice', 'starts_on' => '2032-03-01', 'ends_on' => '2032-12-15']), 'academic_years_school_id_name_unique');
    });
});

it('allows the same dates in two different schools', function (): void {
    [$a, $b] = twoSchools();

    foreach ([$a, $b] as $school) {
        inSchool($school, fn () => AcademicYear::factory()->current()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']));
    }

    expect(inSchool($a, fn (): int => AcademicYear::query()->count()))->toBe(1)
        ->and(inSchool($b, fn (): int => AcademicYear::query()->count()))->toBe(1);
});

/** @return list<string> the school's years as "name:status", in date order */
function yearStatuses(): array
{
    return array_values(AcademicYear::query()->orderBy('starts_on')->get()
        ->map(fn (AcademicYear $y): string => "{$y->name}:{$y->status->value}")->all());
}

it('reopens the most recently closed year and sends the current one back to upcoming', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        AcademicYear::factory()->closed()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
        $y26 = AcademicYear::factory()->closed()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);

        app(ReopenYear::class)->handle($y26);

        expect(yearStatuses())->toBe(['2025:closed', '2026:current', '2027:upcoming'])
            ->and($y26->status->value)->toBe('current')
            ->and(dbStrings("select action from audit_events where subject_id = ? and action like '%.updated'", [$y26->id]))->toBe(['school.academic_year.updated']);
    });
});

it('reopens a year when the year it replaced already has enrolments, and leaves them as they are', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $y26 = AcademicYear::factory()->closed()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $y27 = AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $enrolment = Enrolment::factory()->create(['academic_year_id' => $y27->id]);

        app(ReopenYear::class)->handle($y26);

        $stored = Enrolment::query()->findOrFail($enrolment->id);
        expect(yearStatuses())->toBe(['2026:current', '2027:upcoming'])
            ->and($stored->status)->toBe(EnrolmentStatus::Active)
            ->and($stored->academic_year_id)->toBe($y27->id);
    });
});

it('reopens the latest closed year when no year is current', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $y26 = AcademicYear::factory()->closed()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);

        app(ReopenYear::class)->handle($y26);

        expect(yearStatuses())->toBe(['2026:current', '2027:upcoming']);
    });
});

it('refuses to reopen a closed year that is not the most recently ended one', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $y25 = AcademicYear::factory()->closed()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
        AcademicYear::factory()->closed()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);

        expect(refusedWith(fn () => app(ReopenYear::class)->handle($y25)))->toBe('status|school.year.reopen_not_latest')
            ->and(yearStatuses())->toBe(['2025:closed', '2026:closed', '2027:current']);
    });
});

it('refuses to reopen a year that is not closed, deciding on the year as stored', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $current = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $upcoming = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);

        expect(refusedWith(fn () => app(ReopenYear::class)->handle($current)))->toBe('status|school.year.reopen_not_closed')
            ->and(refusedWith(fn () => app(ReopenYear::class)->handle($upcoming)))->toBe('status|school.year.reopen_not_closed');

        // A caller's stale copy that says closed does not make it so.
        $stale = AcademicYear::query()->findOrFail($upcoming->id)->forceFill(['status' => 'closed']);
        expect(refusedWith(fn () => app(ReopenYear::class)->handle($stale)))->toBe('status|school.year.reopen_not_closed')
            ->and(yearStatuses())->toBe(['2026:current', '2027:upcoming']);
    });
});
