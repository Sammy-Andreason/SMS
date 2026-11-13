<?php

declare(strict_types=1);

use App\Modules\School\Actions\MakeYearCurrent;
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
