<?php

declare(strict_types=1);

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Actions\SaveAcademicYear;
use App\Modules\School\Actions\SaveClass;
use App\Modules\School\Actions\SaveSubject;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Subject;
use App\Platform\Http\FieldError;
use Illuminate\Support\Carbon;

/**
 * The "field|message key" an Action refuses with, or null when it saves. Every key must have a translation.
 *
 * @param  Closure(): mixed  $save
 */
function refusal(Closure $save): ?string
{
    try {
        $save();
    } catch (FieldError $e) {
        expect(__($e->messageKey))->not->toBe($e->messageKey);

        return $e->field.'|'.$e->messageKey;
    }

    return null;
}

it('saves an academic year as upcoming and refuses a bad name, date, range or overlap', function (): void {
    [$a, $b] = twoSchools();

    // The same name and dates in another school are no obstacle, and never the reason for a refusal here.
    inSchool($b, fn () => app(SaveAcademicYear::class)->handle(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']));

    inSchool($a, function (): void {
        $save = app(SaveAcademicYear::class);
        $year = $save->handle(['name' => ' 2026 ', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);

        expect($year->name)->toBe('2026')
            ->and($year->status)->toBe(AcademicYearStatus::Upcoming)
            ->and($year->starts_on->toDateString())->toBe('2026-03-01');

        $base = ['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15'];
        foreach ([
            'name|school.year.name_required' => ['name' => '  '],
            'name|school.year.name_required ' => ['name' => str_repeat('a', 256)],
            'name|school.year.name_taken' => ['name' => '2026'],
            'starts_on|school.year.date_invalid' => ['starts_on' => '2027-02-30'],
            'ends_on|school.year.date_invalid' => ['ends_on' => 'December'],
            'ends_on|school.year.ends_before_start' => ['ends_on' => '2027-03-01'],
            'starts_on|school.year.overlaps' => ['starts_on' => '2026-12-15'],
        ] as $expected => $change) {
            expect(refusal(fn () => $save->handle([...$base, ...$change])))->toBe(trim($expected));
        }
        expect(AcademicYear::query()->count())->toBe(1);

        // An update may leave keys out; the status never moves through this Action.
        $save->handle(['name' => 'AY 2026', 'status' => 'current'], $year);
        $stored = AcademicYear::query()->findOrFail($year->id);
        expect($stored->name)->toBe('AY 2026')
            ->and($stored->status)->toBe(AcademicYearStatus::Upcoming)
            ->and(refusal(fn () => $save->handle(['ends_on' => '2026-02-01'], $year)))->toBe('ends_on|school.year.ends_before_start');

        // A year does not overlap itself.
        expect(refusal(fn () => $save->handle(['ends_on' => '2026-12-20'], $year)))->toBeNull();
    });
});

it('saves a class, parses its position and archives and unarchives it', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $save = app(SaveClass::class);
        $class = $save->handle(['name' => ' V ', 'position' => '7']);

        expect($class->name)->toBe('V')
            ->and(SchoolClass::query()->findOrFail($class->id)->position)->toBe(7)
            ->and($class->archived_at)->toBeNull();

        foreach ([
            'name|school.class.name_required' => ['name' => ''],
            'name|school.class.name_required ' => ['name' => str_repeat('a', 256)],
            'name|school.class.name_taken' => ['name' => 'V'],
            'position|school.class.position_invalid' => ['position' => '-1'],
            'position|school.class.position_invalid ' => ['position' => '1.5'],
            'position|school.class.position_invalid  ' => ['position' => 10000],
            'position|school.class.position_invalid   ' => ['position' => null],
            'archived|school.class.archived_invalid' => ['archived' => 'yes please'],
        ] as $expected => $change) {
            expect(refusal(fn () => $save->handle(['name' => 'VI', 'position' => 8, ...$change])))->toBe(trim($expected));
        }
        expect(SchoolClass::query()->count())->toBe(1);

        // A form sends '1' and JSON may send 'true': both archive. The first archive date is kept.
        Carbon::setTestNow('2026-05-01 06:00:00');
        $save->handle(['archived' => '1'], $class);
        Carbon::setTestNow('2026-06-01 06:00:00');
        $save->handle(['archived' => 'true'], $class);
        expect(SchoolClass::query()->findOrFail($class->id)->archived_at?->toDateString())->toBe('2026-05-01');

        $save->handle(['archived' => '0'], $class);
        expect(SchoolClass::query()->findOrFail($class->id)->archived_at)->toBeNull();

        // Something that is not a boolean neither archives nor (as it used to) silently unarchives.
        $save->handle(['archived' => true], $class);
        expect(refusal(fn () => $save->handle(['archived' => 'archived'], $class)))->toBe('archived|school.class.archived_invalid')
            ->and(SchoolClass::query()->findOrFail($class->id)->archived_at)->not->toBeNull();
    });
});

it('saves a subject with an optional code and archives and unarchives it', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $save = app(SaveSubject::class);
        $subject = $save->handle(['name' => ' Mathematics ', 'code' => ' MAT ']);

        expect($subject->name)->toBe('Mathematics')
            ->and($subject->code)->toBe('MAT')
            ->and($save->handle(['code' => '  '], $subject)->code)->toBeNull();

        foreach ([
            'name|school.subject.name_required' => ['name' => null],
            'name|school.subject.name_required ' => ['name' => str_repeat('a', 256)],
            'name|school.subject.name_taken' => ['name' => 'Mathematics'],
            'code|school.subject.code_invalid' => ['code' => ['MAT']],
            'code|school.subject.code_invalid ' => ['code' => str_repeat('a', 256)],
            'archived|school.subject.archived_invalid' => ['archived' => 'maybe'],
        ] as $expected => $change) {
            expect(refusal(fn () => $save->handle(['name' => 'Dzongkha', ...$change])))->toBe(trim($expected));
        }
        expect(Subject::query()->count())->toBe(1);

        $save->handle(['archived' => 'true'], $subject);
        expect(Subject::query()->findOrFail($subject->id)->archived_at)->not->toBeNull();
        $save->handle(['archived' => false], $subject);
        expect(Subject::query()->findOrFail($subject->id)->archived_at)->toBeNull();
    });
});
