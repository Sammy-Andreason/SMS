<?php

declare(strict_types=1);

use App\Modules\School\Actions\SyncClassSubjects;
use App\Modules\School\Models\ClassSubject;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Subject;
use App\Platform\Http\FieldError;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('assigns subjects to a class once', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $class = SchoolClass::factory()->create();
        $maths = Subject::factory()->create(['name' => 'Mathematics']);
        $dzongkha = Subject::factory()->create(['name' => 'Dzongkha']);

        app(SyncClassSubjects::class)->handle($class, [$maths->id, $dzongkha->id, $maths->id]);
        expect(ClassSubject::query()->where('class_id', $class->id)->count())->toBe(2);

        // Syncing again keeps the rows that stay and removes the ones that go.
        app(SyncClassSubjects::class)->handle($class, [$dzongkha->id]);
        expect(ClassSubject::query()->where('class_id', $class->id)->pluck('subject_id')->all())->toBe([$dzongkha->id]);

        // The database refuses a second row for the same pair.
        expect(fn () => DB::transaction(fn () => ClassSubject::factory()->create(['class_id' => $class->id, 'subject_id' => $dzongkha->id])))
            ->toThrow(QueryException::class);
    });
});

it('refuses a malformed or unknown subject id with a field error', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $class = SchoolClass::factory()->create();
        $subject = Subject::factory()->create();

        foreach (['x', '0198a000-0000-7000-8000-000000000000'] as $bad) {
            $error = null;
            try {
                app(SyncClassSubjects::class)->handle($class, [$subject->id, $bad]);
            } catch (FieldError $e) {
                $error = $e;
            }
            expect($error?->field)->toBe('subjects')->and($error?->messageKey)->toBe('school.class.subjects_invalid');
        }
        expect(ClassSubject::query()->count())->toBe(0);
    });
});
