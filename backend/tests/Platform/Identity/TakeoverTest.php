<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Platform\Database\GlobalTables;
use App\Platform\Database\SchemaInspector;
use App\Platform\Identity\ContactDirectory;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

// Review Focus 1: a contact a school types in can never extend a login into another school.

it('does not let a phone added by school A reach a school-B login', function () {
    [$a, $b] = twoSchools();
    $binder = app(IdentityBinder::class);
    $directory = app(ContactDirectory::class);

    // B: guardian (email E) of a child; U verifies E -> U bound in B.
    $guardianB = inSchool($b, fn () => Guardian::factory()->create(['email' => 'e@example.com']));
    $childB = inSchool($b, fn () => Student::factory()->create(['phone' => '+97517900001']));
    $u = $binder->onVerified(identifierOf('e@example.com'));
    expect(collect(bindingsIn($b))->pluck('user_id')->all())->toBe([$u->id]);

    // A: guardian (email E, phone P), saved through contactChanged -> U bound in A, because U proved E.
    $guardianA = inSchool($a, fn () => Guardian::factory()->create(['email' => 'e@example.com', 'phone' => '+97517900002']));
    inSchool($a, fn () => DB::transaction(fn () => $binder->contactChanged(SubjectKind::Guardian, $guardianA->id, null, null, 'e@example.com', '+97517900002')));
    expect(bindingsIn($a))->toBe([
        ['user_id' => $u->id, 'kind' => 'guardian', 'subject_id' => $guardianA->id, 'matched_on' => 'email'],
    ]);

    // P was never added to U.
    expect($u->identifiers()->pluck('value')->all())->toBe(['e@example.com']);

    // Holder of P verifies P -> a new user U2, bound only in A.
    $u2 = $binder->onVerified(identifierOf('17900002'));
    expect($u2->id)->not->toBe($u->id);
    expect($directory->schoolsFor($u2))->toBe([['school_id' => $a->id, 'kind' => SubjectKind::Guardian]]);
    expect(collect(bindingsIn($a))->where('user_id', $u2->id)->values()->all())->toBe([
        ['user_id' => $u2->id, 'kind' => 'guardian', 'subject_id' => $guardianA->id, 'matched_on' => 'phone'],
    ]);

    // Inverse: nothing in B belongs to U2, seen from inside B.
    expect(collect($directory->schoolsFor($u2))->pluck('school_id')->all())->not->toContain($b->id);
    inSchool($b, function () use ($u2, $guardianB, $childB): void {
        expect(DB::table('school_logins')->where('user_id', $u2->id)->count())->toBe(0)
            ->and(DB::table('school_logins')->where('guardian_id', $guardianB->id)->pluck('user_id')->all())->not->toContain($u2->id)
            ->and(DB::table('school_logins')->where('student_id', $childB->id)->count())->toBe(0);
    });

    // And U still reaches B only through the contact U proved.
    expect(collect($directory->schoolsFor($u))->pluck('school_id')->sort()->values()->all())
        ->toBe(collect([$a->id, $b->id])->sort()->values()->all());
});

/**
 * Row counts per table that school A can read, except school_logins (never shown to a school, ARCHITECTURE 3.12).
 *
 * @return array<string, int>
 */
function rowsVisibleTo(School $school): array
{
    $tables = array_values(array_filter(
        SchemaInspector::tableNames(),
        fn (string $table): bool => ! in_array($table, [...GlobalTables::ALL, 'school_logins'], true),
    ));

    return inSchool($school, function () use ($tables): array {
        $counts = [];

        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    });
}

it('gives school A the same outcome whether a contact is known elsewhere or not', function () {
    Queue::fake();
    Mail::fake();
    $binder = app(IdentityBinder::class);
    [$known, $unknown, $elsewhere] = [School::factory()->create(), School::factory()->create(), School::factory()->create()];

    // The known contact belongs to a verified user through another school.
    inSchool($elsewhere, fn () => Guardian::factory()->create(['email' => 'known@example.com']));
    $binder->onVerified(identifierOf('known@example.com'));
    Queue::assertNothingPushed();

    $outcome = function (School $school, string $email, string $phone) use ($binder): array {
        $guardian = inSchool($school, fn () => Guardian::factory()->create(['name' => 'Same Name', 'email' => $email, 'phone' => $phone]));

        // contactChanged returns nothing, and it does not throw: on save, then on clearing the email.
        inSchool($school, fn () => DB::transaction(fn () => $binder->contactChanged(SubjectKind::Guardian, $guardian->id, null, null, $email, $phone)));
        inSchool($school, fn () => DB::transaction(function () use ($binder, $guardian, $email, $phone): void {
            $guardian->forceFill(['email' => null])->save();
            $binder->contactChanged(SubjectKind::Guardian, $guardian->id, $email, $phone, null, $phone);
        }));

        $row = inSchool($school, fn () => Guardian::query()->sole());

        return [
            'rows' => rowsVisibleTo($school),
            'guardian' => collect($row->getAttributes())->except(['id', 'school_id', 'email', 'phone', 'created_at', 'updated_at'])->all(),
        ];
    };

    $withKnown = $outcome($known, 'known@example.com', '+97517900011');
    $withUnknown = $outcome($unknown, 'unknown@example.com', '+97517900012');

    expect($withKnown)->toBe($withUnknown);
    expect((string) (new ReflectionMethod(IdentityBinder::class, 'contactChanged'))->getReturnType())->toBe('void');
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});
