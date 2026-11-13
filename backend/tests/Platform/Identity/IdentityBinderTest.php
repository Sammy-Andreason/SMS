<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Identity\ContactDirectory;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolSwitchInTransaction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

function binder(): IdentityBinder
{
    return app(IdentityBinder::class);
}

/** @return array{users: int, identifiers: int} */
function globalIdentityCounts(): array
{
    return ['users' => User::query()->count(), 'identifiers' => UserIdentifier::query()->count()];
}

it('creates the user and binds every matching record across two schools on verify', function () {
    Carbon::setTestNow('2026-11-12 08:00:00');
    [$a, $b] = twoSchools();
    $guardian = inSchool($a, fn () => Guardian::factory()->create(['name' => 'Pema Wangmo', 'email' => 'pema@example.com']));
    $staff = inSchool($b, fn () => Staff::factory()->create(['email' => 'pema@example.com']));
    $student = inSchool($b, fn () => Student::factory()->create(['email' => 'pema@example.com', 'login_enabled' => true]));

    $user = binder()->onVerified(identifierOf(' Pema@Example.com '));

    $identifier = UserIdentifier::query()->where('user_id', $user->id)->sole();
    expect($identifier->type)->toBe(IdentifierType::Email)
        ->and($identifier->value)->toBe('pema@example.com')
        ->and($identifier->verified_at?->toIso8601String())->toBe(Carbon::now()->toIso8601String())
        ->and($user->fresh()?->last_login_at?->toIso8601String())->toBe(Carbon::now()->toIso8601String());

    $firstSchool = collect([$a, $b])->sortBy('id')->first();
    expect($user->display_name)->toBe($firstSchool?->is($a) ? 'Pema Wangmo' : $staff->name);

    expect(bindingsIn($a))->toBe([
        ['user_id' => $user->id, 'kind' => 'guardian', 'subject_id' => $guardian->id, 'matched_on' => 'email'],
    ]);
    expect(collect(bindingsIn($b))->map(fn (array $row): string => "{$row['kind']}:{$row['subject_id']}")->sort()->values()->all())
        ->toBe(collect(["staff:{$staff->id}", "student:{$student->id}"])->sort()->values()->all());

    expect(app(ContactDirectory::class)->schoolsFor($user))->toHaveCount(3);
    expect(dbSchoolSetting())->toBe('');

    // A second verification finds the same user and adds nothing.
    expect(binder()->onVerified(identifierOf('pema@example.com'))->id)->toBe($user->id);
    expect(bindingsIn($a))->toHaveCount(1)
        ->and(bindingsIn($b))->toHaveCount(2)
        ->and(globalIdentityCounts())->toBe(['users' => 1, 'identifiers' => 1]);
});

it('names a student user from first and last name', function () {
    [$a] = twoSchools();
    inSchool($a, fn () => Student::factory()->create(['first_name' => 'Karma', 'last_name' => 'Dorji', 'phone' => '+97577200001', 'login_enabled' => true]));

    expect(binder()->onVerified(identifierOf('77200001'))->display_name)->toBe('Karma Dorji');
});

it('binds once when the same contact is on two student rows in one school', function () {
    // Guardians are unique per phone within a school (siblings share one record); two students may still carry
    // the same contact.
    [$a] = twoSchools();
    $first = inSchool($a, fn () => Student::factory()->create(['phone' => '+97517200001', 'login_enabled' => true]));
    $second = inSchool($a, fn () => Student::factory()->create(['phone' => '+97517200001', 'login_enabled' => true]));

    $user = binder()->onVerified(identifierOf('17200001'));
    binder()->onVerified(identifierOf('17200001'));
    inSchool($a, fn () => DB::transaction(fn () => binder()->contactChanged(SubjectKind::Student, $first->id, null, '+97517200001', null, '+97517200001')));

    // One binding per record, each created once; the school is listed once.
    expect(collect(bindingsIn($a))->pluck('subject_id')->sort()->values()->all())
        ->toBe(collect([$first->id, $second->id])->sort()->values()->all());
    expect(app(ContactDirectory::class)->schoolsFor($user))->toBe([['school_id' => $a->id, 'kind' => SubjectKind::Student]]);
});

it('creates a binding when a school saves a contact that is already a verified identifier', function () {
    [$a] = twoSchools();
    $owner = UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'tashi@example.com']);

    inSchool($a, function () use ($owner): void {
        $guardian = Guardian::factory()->create(['email' => 'tashi@example.com']);
        DB::transaction(fn () => binder()->contactChanged(SubjectKind::Guardian, $guardian->id, null, null, 'tashi@example.com', null));

        expect(dbRows('select user_id, guardian_id, matched_on from school_logins'))->toBe([
            ['user_id' => $owner->user_id, 'guardian_id' => $guardian->id, 'matched_on' => 'email'],
        ]);
    });
});

it('does not bind to an identifier that is not verified', function () {
    [$a] = twoSchools();
    UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'claimed@example.com', 'verified_at' => null]);

    inSchool($a, function (): void {
        $guardian = Guardian::factory()->create(['email' => 'claimed@example.com']);
        binder()->contactChanged(SubjectKind::Guardian, $guardian->id, null, null, 'claimed@example.com', null);

        expect(DB::table('school_logins')->count())->toBe(0);
    });
});

/**
 * What a school's save action does (Task 8): store the normalised contacts, then tell the binder.
 */
function saveGuardianContacts(Guardian $guardian, ?string $email, ?string $phone): void
{
    inSchool(School::query()->findOrFail($guardian->school_id), function () use ($guardian, $email, $phone): void {
        DB::transaction(function () use ($guardian, $email, $phone): void {
            [$oldEmail, $oldPhone] = [$guardian->email, $guardian->phone];
            $guardian->forceFill(['email' => $email, 'phone' => $phone])->save();
            binder()->contactChanged(SubjectKind::Guardian, $guardian->id, $oldEmail, $oldPhone, $email, $phone);
        });
    });
}

it('removes the binding at once when the school changes the contact', function () {
    [$a] = twoSchools();
    $user = User::factory()->create();
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Email, 'value' => 'old@example.com']);
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Phone, 'value' => '+97517300001']);
    $guardian = inSchool($a, fn () => Guardian::factory()->create());

    saveGuardianContacts($guardian, 'old@example.com', null);
    expect(bindingsIn($a))->toHaveCount(1);

    saveGuardianContacts($guardian, 'new@example.com', null);
    expect(bindingsIn($a))->toBe([]);

    // Bound on email and phone: changing only the email keeps the person in through the phone.
    saveGuardianContacts($guardian, 'old@example.com', '+97517300001');
    expect(bindingsIn($a))->toHaveCount(1);
    saveGuardianContacts($guardian, 'new@example.com', '+97517300001');
    expect(bindingsIn($a))->toBe([
        ['user_id' => $user->id, 'kind' => 'guardian', 'subject_id' => $guardian->id, 'matched_on' => 'phone'],
    ]);

    // Cleared contacts (nulls) remove the last binding.
    saveGuardianContacts($guardian, null, null);
    expect(bindingsIn($a))->toBe([]);
});

it('binds only a value the record actually stores', function () {
    [$a] = twoSchools();
    UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'someone@example.com']);
    $guardian = inSchool($a, fn () => Guardian::factory()->create(['email' => 'mine@example.com']));

    inSchool($a, fn () => binder()->contactChanged(SubjectKind::Guardian, $guardian->id, null, null, 'someone@example.com', null));

    expect(bindingsIn($a))->toBe([]);
});

it('binds a student only while login_enabled and active, and unbinds when it is turned off', function () {
    [$a] = twoSchools();
    UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'kid@example.com']);
    $student = inSchool($a, fn () => Student::factory()->create(['email' => 'kid@example.com', 'login_enabled' => false]));
    $save = fn () => inSchool($a, fn () => binder()->contactChanged(SubjectKind::Student, $student->id, 'kid@example.com', null, 'kid@example.com', null));

    $save();
    expect(bindingsIn($a))->toBe([]);

    inSchool($a, fn () => $student->forceFill(['login_enabled' => true])->save());
    $save();
    expect(bindingsIn($a))->toHaveCount(1);

    inSchool($a, fn () => $student->forceFill(['login_enabled' => false])->save());
    $save();
    expect(bindingsIn($a))->toBe([]);
});

it('does not bind archived staff, and subjectRemoved deletes every binding for a record', function () {
    [$a] = twoSchools();
    UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'staff@example.com']);
    $staff = inSchool($a, fn () => Staff::factory()->create(['email' => 'staff@example.com']));

    inSchool($a, fn () => binder()->contactChanged(SubjectKind::Staff, $staff->id, null, null, 'staff@example.com', null));
    expect(bindingsIn($a))->toHaveCount(1);

    inSchool($a, fn () => binder()->subjectRemoved(SubjectKind::Staff, $staff->id));
    expect(bindingsIn($a))->toBe([]);

    inSchool($a, fn () => $staff->forceFill(['archived_at' => Carbon::now()])->save());
    inSchool($a, fn () => binder()->contactChanged(SubjectKind::Staff, $staff->id, null, null, 'staff@example.com', null));
    expect(bindingsIn($a))->toBe([]);
});

it('never creates a user or identifier when a school saves a contact', function () {
    [$a] = twoSchools();
    $known = UserIdentifier::factory()->create(['type' => IdentifierType::Phone, 'value' => '+97517400001']);
    $before = globalIdentityCounts();
    $knownBefore = $known->fresh()?->toArray();
    $guardian = inSchool($a, fn () => Guardian::factory()->create());

    saveGuardianContacts($guardian, 'fresh@example.com', '+97517400001');
    saveGuardianContacts($guardian, 'other@example.com', '+97517400002');

    expect(globalIdentityCounts())->toBe($before)
        ->and($known->fresh()?->toArray())->toBe($knownBefore)
        ->and(UserIdentifier::query()->whereIn('value', ['fresh@example.com', 'other@example.com', '+97517400002'])->exists())->toBeFalse();
});

it('refuses onVerified inside a transaction', function () {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'txn@example.com']));
    $before = globalIdentityCounts();

    expect(fn () => DB::transaction(fn () => binder()->onVerified(identifierOf('txn@example.com'))))
        ->toThrow(SchoolSwitchInTransaction::class);
    // Also with no match at all, so no school switch would have tripped the guard.
    expect(fn () => DB::transaction(fn () => binder()->onVerified(identifierOf('nobody@example.com'))))
        ->toThrow(SchoolSwitchInTransaction::class);

    expect(globalIdentityCounts())->toBe($before);
});

it('never signs the prover in as a user who only claimed the identifier', function () {
    [$a] = twoSchools();
    $claim = UserIdentifier::factory()->create(['type' => IdentifierType::Phone, 'value' => '+97517500001', 'verified_at' => null]);
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517500001']));

    $user = binder()->onVerified(identifierOf('17500001'));

    expect($user->id)->not->toBe($claim->user_id)
        ->and(UserIdentifier::query()->where('value', '+97517500001')->sole()->user_id)->toBe($user->id)
        ->and(UserIdentifier::query()->where('value', '+97517500001')->sole()->verified_at)->not->toBeNull()
        ->and(collect(bindingsIn($a))->pluck('user_id')->all())->toBe([$user->id]);
});

it('creates a user even when nothing matches, named after the identifier', function () {
    $user = binder()->onVerified(identifierOf('lonely@example.com'));

    expect($user->display_name)->toBe('lonely@example.com')
        ->and(app(ContactDirectory::class)->schoolsFor($user))->toBe([]);
});

/**
 * Run $between once, right after onVerified has read its matches and before it binds: a school's save
 * committing in that gap.
 */
function afterMatchesAreRead(callable $between): void
{
    $fired = false;

    DB::listen(function (QueryExecuted $query) use (&$fired, $between): void {
        if (! $fired && str_contains($query->sql, 'identity_matches_for_contact')) {
            $fired = true;
            $between();
        }
    });
}

it('does not bind a record whose contact changed after the matches were read', function () {
    [$a] = twoSchools();
    $guardian = inSchool($a, fn () => Guardian::factory()->create(['email' => 'race@example.com']));
    afterMatchesAreRead(fn () => inSchool($a, fn () => DB::transaction(function () use ($guardian): void {
        $guardian->forceFill(['email' => 'moved@example.com'])->save();
        binder()->contactChanged(SubjectKind::Guardian, $guardian->id, 'race@example.com', null, 'moved@example.com', null);
    })));

    binder()->onVerified(identifierOf('race@example.com'));

    expect(bindingsIn($a))->toBe([]);
});

it('does not bind a record archived or disabled after the matches were read', function () {
    [$a] = twoSchools();
    $staff = inSchool($a, fn () => Staff::factory()->create(['email' => 'gap@example.com']));
    $student = inSchool($a, fn () => Student::factory()->create(['email' => 'gap@example.com', 'login_enabled' => true]));
    afterMatchesAreRead(fn () => inSchool($a, function () use ($staff, $student): void {
        $staff->forceFill(['archived_at' => Carbon::now()])->save();
        binder()->subjectRemoved(SubjectKind::Staff, $staff->id);
        $student->forceFill(['login_enabled' => false])->save();
    }));

    binder()->onVerified(identifierOf('gap@example.com'));

    expect(bindingsIn($a))->toBe([]);
});
