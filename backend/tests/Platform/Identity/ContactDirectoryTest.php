<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Identity\ContactDirectory;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function directory(): ContactDirectory
{
    return app(ContactDirectory::class);
}

it('knows a guardian\'s phone and a staff email', function () {
    [$a, $b] = twoSchools();
    $guardian = inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517100001']));
    $staff = inSchool($b, fn () => Staff::factory()->create(['email' => 'pema@example.com']));

    // No school is set: the definer functions read across schools anyway.
    expect(dbSchoolSetting())->toBe('');
    expect(directory()->isKnown(identifierOf('17100001')))->toBeTrue()
        ->and(directory()->isKnown(identifierOf('Pema@Example.com')))->toBeTrue()
        ->and(directory()->isKnown(identifierOf('nobody@example.com')))->toBeFalse()
        ->and(directory()->isKnown(identifierOf('17100002')))->toBeFalse();

    expect(directory()->matches(identifierOf('17100001')))->toBe([
        ['school_id' => $a->id, 'kind' => SubjectKind::Guardian, 'subject_id' => $guardian->id],
    ]);
    expect(directory()->matches(identifierOf('pema@example.com')))->toBe([
        ['school_id' => $b->id, 'kind' => SubjectKind::Staff, 'subject_id' => $staff->id],
    ]);
});

it('matches on the identifier type only: an email value never matches a phone column', function () {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'x@example.com', 'phone' => '+97517100001']));

    expect(dbStrings('select identity_contact_known(?, ?)::text', ['phone', 'x@example.com']))->toBe(['false'])
        ->and(dbStrings('select identity_contact_known(?, ?)::text', ['email', '+97517100001']))->toBe(['false'])
        ->and(dbStrings('select identity_contact_known(?, ?)::text', ['nonsense', '+97517100001']))->toBe(['false'])
        ->and(dbStrings('select identity_contact_known(null, null)::text'))->toBe(['false']);
});

it('does not know an archived staff member\'s email', function () {
    [$a] = twoSchools();
    inSchool($a, fn () => Staff::factory()->create(['email' => 'gone@example.com', 'archived_at' => Carbon::now()]));

    expect(directory()->isKnown(identifierOf('gone@example.com')))->toBeFalse()
        ->and(directory()->matches(identifierOf('gone@example.com')))->toBe([]);
});

it('does not know a student contact unless login_enabled', function () {
    [$a] = twoSchools();
    $student = inSchool($a, fn () => Student::factory()->create(['email' => 'kid@example.com', 'login_enabled' => false]));

    expect(directory()->isKnown(identifierOf('kid@example.com')))->toBeFalse();

    inSchool($a, fn () => $student->forceFill(['login_enabled' => true])->save());
    expect(directory()->isKnown(identifierOf('kid@example.com')))->toBeTrue()
        ->and(directory()->matches(identifierOf('kid@example.com')))->toBe([
            ['school_id' => $a->id, 'kind' => SubjectKind::Student, 'subject_id' => $student->id],
        ]);

    // A student who has left is not a login, even with the flag still on.
    inSchool($a, fn () => $student->forceFill(['status' => StudentStatus::Left])->save());
    expect(directory()->isKnown(identifierOf('kid@example.com')))->toBeFalse();
});

it('does not count a student row that only holds a parent\'s phone as a student match', function () {
    [$a] = twoSchools();
    $guardian = inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97577100001']));
    inSchool($a, fn () => Student::factory()->create(['phone' => '+97577100001', 'login_enabled' => false]));

    expect(directory()->matches(identifierOf('77100001')))->toBe([
        ['school_id' => $a->id, 'kind' => SubjectKind::Guardian, 'subject_id' => $guardian->id],
    ]);
});

it('lists a user\'s schools from bindings, once per kind, and leaves out inactive schools', function () {
    [$a, $b] = twoSchools();
    $closed = School::factory()->create(['is_active' => false]);
    $user = User::factory()->create();

    foreach ([$a, $a, $b, $closed] as $school) {
        inSchool($school, function () use ($user): void {
            $guardian = Guardian::factory()->create();
            DB::table('school_logins')->insert([
                'id' => (string) Str::uuid7(), 'school_id' => $guardian->school_id, 'user_id' => $user->id,
                'subject_kind' => SubjectKind::Guardian->value, 'guardian_id' => $guardian->id,
                'matched_on' => IdentifierType::Email->value, 'bound_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    $schools = directory()->schoolsFor($user);

    expect($schools)->toHaveCount(2)
        ->and(collect($schools)->pluck('school_id')->sort()->values()->all())->toBe(collect([$a->id, $b->id])->sort()->values()->all())
        ->and(collect($schools)->pluck('kind')->unique()->all())->toBe([SubjectKind::Guardian]);
    expect(directory()->schoolsFor(User::factory()->create()))->toBe([]);
});

it('rejects contacts that are not stored normalised', function (string $table, array $row, string $column, string $value) {
    [$a] = twoSchools();

    inSchool($a, function () use ($table, $row, $column, $value, $a): void {
        $insert = fn (?string $contact) => DB::transaction(fn () => DB::table($table)->insert([
            ...$row, 'id' => (string) Str::uuid7(), 'school_id' => $a->id, $column => $contact,
            'created_at' => now(), 'updated_at' => now(),
        ]));

        expect(fn () => $insert($value))->toThrow(QueryException::class, 'violates check constraint');
        $insert(null); // null is fine
        expect(DB::table($table)->count())->toBe(1);
    });
})->with(function (): array {
    $people = ['staff' => ['name' => 'N'], 'guardians' => ['name' => 'N'], 'students' => ['first_name' => 'F', 'last_name' => 'L']];
    $cases = [];

    foreach ($people as $table => $row) {
        foreach (['email' => ['Pema@Example.com', ' pema@example.com'], 'phone' => ['17123456', '+97518123456', '+975171234567', '+975 17123456']] as $column => $values) {
            foreach ($values as $value) {
                $cases["{$table}.{$column} {$value}"] = [$table, $row, $column, $value];
            }
        }
    }

    return $cases;
});
