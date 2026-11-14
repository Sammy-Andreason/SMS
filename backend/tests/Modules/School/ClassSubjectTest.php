<?php

declare(strict_types=1);

use App\Modules\School\Actions\SyncClassSubjects;
use App\Modules\School\Models\ClassSubject;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Subject;
use App\Platform\Http\FieldError;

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
        expectViolation(fn () => ClassSubject::factory()->create(['class_id' => $class->id, 'subject_id' => $dzongkha->id]), 'class_subjects_school_id_class_id_subject_id_unique');
    });
});

it('refuses a malformed, unknown or other-school subject id with a field error', function (): void {
    [$a, $b] = twoSchools();

    $foreign = inSchool($b, fn (): string => Subject::factory()->create()->id);

    inSchool($a, function () use ($foreign): void {
        $class = SchoolClass::factory()->create();
        $subject = Subject::factory()->create();

        // 7 and null are what a broken form sends: refused like the rest, not a PHP warning.
        foreach (['x', '0198a000-0000-7000-8000-000000000000', $foreign, 7, null, ['x']] as $bad) {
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

it('reads a subject id in any letter case as the same subject', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $class = SchoolClass::factory()->create();
        $maths = Subject::factory()->create(['name' => 'Mathematics']);
        $science = Subject::factory()->create(['name' => 'Science']);

        // An API client or an import may send upper-case uuids; the database stores them in lower case.
        app(SyncClassSubjects::class)->handle($class, [strtoupper($maths->id), $maths->id, strtoupper($science->id)]);
        expect(ClassSubject::query()->where('class_id', $class->id)->orderBy('subject_id')->pluck('subject_id')->all())
            ->toBe(collect([$maths->id, $science->id])->sort()->values()->all());

        // The same list again, in upper case, keeps both rows (neither is deleted and made again).
        $rows = ClassSubject::query()->where('class_id', $class->id)->orderBy('id')->pluck('id')->all();
        app(SyncClassSubjects::class)->handle($class, [strtoupper($science->id), strtoupper($maths->id)]);
        expect(ClassSubject::query()->where('class_id', $class->id)->orderBy('id')->pluck('id')->all())->toBe($rows);
    });
});
