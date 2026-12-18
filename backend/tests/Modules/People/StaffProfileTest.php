<?php

declare(strict_types=1);

use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\EmploymentType;
use App\Modules\People\Livewire\Staff\Form;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

/**
 * The staff record's profile (Stage 2 part 2, P2): the CID (encrypted, blind index, unique among the school's staff,
 * changed only by people.staff.private holders, T5), the employment type (T6), the contract and probation end dates
 * and the qualifications.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * @param  array<string, mixed>  $data
 */
function saveProfile(School $school, array $data, ?Staff $staff = null): Staff
{
    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle($data, $staff));
}

/**
 * @param  array<string, mixed>  $data
 */
function profileError(School $school, array $data, ?Staff $staff = null): ?FieldError
{
    try {
        saveProfile($school, $data, $staff);
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

function storedProfile(School $school, Staff $staff): Staff
{
    return inSchool($school, fn (): Staff => Staff::query()->findOrFail($staff->id));
}

it('stores a staff CID encrypted with its blind index and never in clear', function (): void {
    [$a] = twoSchools();

    $staff = saveProfile($a, ['name' => 'Karma', 'cid' => ' 1150 1001 234 ', 'roles' => []]);

    $row = inSchool($a, fn (): array => dbRow('select cid_encrypted, cid_hash from staff where id = ?', [$staff->id]));
    expect($row['cid_encrypted'])->toBeString()
        ->and($row['cid_hash'])->toBeString()
        ->and((string) json_encode($row))->not->toContain('11501001234')
        ->and(storedProfile($a, $staff)->cid)->toBe('11501001234')
        // Never serialised.
        ->and(array_key_exists('cid_encrypted', storedProfile($a, $staff)->toArray()))->toBeFalse()
        ->and(array_key_exists('cid_hash', storedProfile($a, $staff)->toArray()))->toBeFalse();

    saveProfile($a, ['cid' => '11509998887'], $staff);

    $audit = inSchool($a, fn (): array => dbStrings("select coalesce(\"before\"::text, '') || coalesce(\"after\"::text, '') from audit_events where subject_id = ?", [$staff->id]));
    expect($audit)->toHaveCount(2);
    foreach ($audit as $json) {
        expect(str_contains($json, '11501001234'))->toBeFalse()
            ->and(str_contains($json, '11509998887'))->toBeFalse()
            ->and(str_contains($json, '[redacted]'))->toBeTrue();
    }

    // The same CID given again is not a change: nothing is re-encrypted, so nothing is audited.
    saveProfile($a, ['cid' => '11509998887'], $staff);
    expect(inSchool($a, fn (): array => dbStrings('select id from audit_events where subject_id = ?', [$staff->id])))->toHaveCount(2);

    // Blank clears both columns.
    saveProfile($a, ['cid' => '  '], $staff);
    expect(inSchool($a, fn (): array => dbRow('select cid_encrypted, cid_hash from staff where id = ?', [$staff->id])))
        ->toBe(['cid_encrypted' => null, 'cid_hash' => null]);
});

it('refuses a CID another staff member of the school holds, naming the cid field', function (): void {
    [$a] = twoSchools();
    saveProfile($a, ['name' => 'Karma', 'cid' => '11501001234', 'roles' => []]);

    $error = profileError($a, ['name' => 'Pema', 'cid' => '1150 1001 234', 'roles' => []]);

    expect($error?->field)->toBe('cid')
        ->and($error?->messageKey)->toBe('people.staff.cid_taken')
        ->and(str_contains((string) $error?->getMessage(), '1234'))->toBeFalse()
        ->and(inSchool($a, fn (): int => Staff::query()->count()))->toBe(1);

    // A CID longer than 32 characters is refused, and the refusal carries none of it.
    $error = profileError($a, ['name' => 'Pema', 'cid' => 'X7'.str_repeat('5', 31), 'roles' => []]);
    expect($error?->field)->toBe('cid')
        ->and($error?->messageKey)->toBe('people.staff.cid_invalid')
        ->and(str_contains((string) $error?->getMessage(), 'X7'))->toBeFalse();

    // The database refuses the duplicate too.
    inSchool($a, fn () => expectViolation(fn () => Staff::factory()->create(['cid' => '11501001234']), 'staff_school_id_cid_hash_unique'));
});

it('accepts the same CID at another school', function (): void {
    [$a, $b] = twoSchools();

    $first = saveProfile($a, ['name' => 'Karma', 'cid' => '11501001234', 'roles' => []]);
    $second = saveProfile($b, ['name' => 'Karma', 'cid' => '11501001234', 'roles' => []]);

    expect(storedProfile($a, $first)->cid)->toBe('11501001234')
        ->and(storedProfile($b, $second)->cid)->toBe('11501001234');
});

it('reports a staff number clash as staff_no and a CID clash as cid', function (string $clash, string $field, string $key): void {
    // N6: the insert's statement names every column it sets, staff_no and cid_hash both, so only the index the
    // database named tells the two apart. The other request inserts after this save has checked, before it writes.
    [$a] = twoSchools();
    $raced = false;
    $racer = $clash === 'staff_no' ? ['staff_no' => 'T-009'] : ['cid' => '11501001234'];

    Staff::creating(function (Staff $staff) use (&$raced, $racer): void {
        if (! $raced && $staff->name === 'Second') {
            $raced = true;
            Staff::factory()->create(['name' => 'First', ...$racer]);
        }
    });

    $error = profileError($a, ['name' => 'Second', 'staff_no' => $clash === 'staff_no' ? 'T-009' : 'T-010', 'cid' => $clash === 'cid' ? '11501001234' : '11509998887', 'roles' => []]);

    expect($raced)->toBeTrue()
        ->and($error?->field)->toBe($field)
        ->and($error?->messageKey)->toBe($key)
        ->and(inSchool($a, fn (): bool => Staff::query()->where('name', 'Second')->exists()))->toBeFalse();
})->with([
    'staff number' => ['staff_no', 'staff_no', 'people.staff.staff_no_taken'],
    'CID' => ['cid', 'cid', 'people.staff.cid_taken'],
]);

it('refuses changing the CID without people.staff.private', function (): void {
    [$a] = twoSchools();
    $staff = saveProfile($a, ['name' => 'Karma', 'cid' => '11501001234', 'roles' => []]);
    $other = saveProfile($a, ['name' => 'Pema', 'cid' => '11509998887', 'roles' => []]);

    // A principal may view staff but not their private details.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));

    foreach (['11505556667', '', '11509998887'] as $cid) {
        // Refused before the CID is looked up: the answer never says whether another staff member holds it.
        $error = profileError($a, ['cid' => $cid], $staff);
        expect($error?->field)->toBe('cid')
            ->and($error?->messageKey)->toBe('people.staff.cid_not_allowed');
    }
    expect(storedProfile($a, $staff)->cid)->toBe('11501001234');

    // The stored CID given again is refused the same (M6): the answer never tells a right guess from a wrong one. A
    // save that leaves the CID out keeps it.
    expect(profileError($a, ['cid' => '1150 1001 234', 'qualifications' => 'B.Ed'], $staff)?->messageKey)->toBe('people.staff.cid_not_allowed');
    saveProfile($a, ['qualifications' => 'B.Ed'], $staff);
    saveProfile($a, ['name' => 'Karma D.'], $staff);
    expect(storedProfile($a, $staff)->cid)->toBe('11501001234')
        ->and(storedProfile($a, $staff)->qualifications)->toBe('B.Ed')
        ->and(storedProfile($a, $other)->cid)->toBe('11509998887');

    // The school admin holds it.
    ActsInSchool::setupAdmin($a);
    saveProfile($a, ['cid' => '11505556667'], $staff);
    expect(storedProfile($a, $staff)->cid)->toBe('11505556667');
});

it('saves employment type, contract and probation end dates and qualifications, and clears them when blank', function (): void {
    [$a] = twoSchools();

    $staff = saveProfile($a, [
        'name' => 'Karma', 'roles' => [],
        'employment_type' => 'contract', 'contract_ends_on' => '2027-06-30', 'probation_ends_on' => '2027-01-31',
        'qualifications' => "B.Ed, Paro College of Education\nM.A. English",
    ]);

    $stored = storedProfile($a, $staff);
    expect($stored->employment_type)->toBe(EmploymentType::Contract)
        ->and($stored->contract_ends_on?->toDateString())->toBe('2027-06-30')
        ->and($stored->probation_ends_on?->toDateString())->toBe('2027-01-31')
        ->and($stored->qualifications)->toBe("B.Ed, Paro College of Education\nM.A. English");

    // Each is optional on update: an absent key leaves it, a blank one clears it.
    saveProfile($a, ['employment_type' => EmploymentType::PartTime], $staff);
    expect(storedProfile($a, $staff)->employment_type)->toBe(EmploymentType::PartTime)
        ->and(storedProfile($a, $staff)->contract_ends_on?->toDateString())->toBe('2027-06-30');

    saveProfile($a, ['employment_type' => '', 'contract_ends_on' => '', 'probation_ends_on' => null, 'qualifications' => '  '], $staff);
    expect(inSchool($a, fn (): array => dbRow('select employment_type, contract_ends_on, probation_ends_on, qualifications from staff where id = ?', [$staff->id])))
        ->toBe(['employment_type' => null, 'contract_ends_on' => null, 'probation_ends_on' => null, 'qualifications' => null]);

    // Qualifications up to 2,000 characters; dates must be dates.
    expect(saveProfile($a, ['qualifications' => str_repeat('q', 2000)], $staff)->qualifications)->toHaveLength(2000)
        ->and(profileError($a, ['qualifications' => str_repeat('q', 2001)], $staff)?->messageKey)->toBe('people.staff.qualifications_invalid')
        ->and(profileError($a, ['contract_ends_on' => '2027-02-30'], $staff)?->messageKey)->toBe('people.staff.contract_ends_on_invalid')
        ->and(profileError($a, ['probation_ends_on' => 'soon'], $staff)?->messageKey)->toBe('people.staff.probation_ends_on_invalid');
});

it('refuses an employment type that is not one of the four', function (): void {
    [$a] = twoSchools();

    expect(array_map(fn (EmploymentType $type): string => $type->value, EmploymentType::cases()))
        ->toBe(['permanent', 'contract', 'part_time', 'visiting'])
        ->and(EmploymentType::options())->toBe(['permanent' => 'Permanent', 'contract' => 'Contract', 'part_time' => 'Part-time', 'visiting' => 'Visiting']);

    $error = profileError($a, ['name' => 'Karma', 'employment_type' => 'temporary', 'roles' => []]);
    expect($error?->field)->toBe('employment_type')
        ->and($error?->messageKey)->toBe('people.staff.employment_type_invalid')
        ->and(inSchool($a, fn (): int => Staff::query()->count()))->toBe(0);

    // The database refuses it too.
    $staff = saveProfile($a, ['name' => 'Karma', 'roles' => []]);
    inSchool($a, fn () => expectViolation(fn () => DB::update("update staff set employment_type = 'temporary' where id = ?", [$staff->id]), 'staff_employment_type_check'));
});

it('keeps the CID when private details are granted while the staff form is open (M9)', function (): void {
    [$a] = twoSchools();
    $staff = saveProfile($a, ['name' => 'Karma', 'cid' => '11501001234', 'roles' => []]);
    // A principal who may manage staff, not see private details, opens the form: the CID is not loaded.
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $grant = fn (string $permission) => inSchool($a, fn () => SchoolRolePermission::factory()->create([
        'role_id' => app(SchoolRoles::class)->builtIn(Role::Principal)->id, 'permission' => $permission,
    ]));
    $grant('people.staff.manage');
    ActsInSchool::signedIn($a, $principal);
    $form = Livewire::test(Form::class, ['staff' => $staff]);
    $form->assertSet('cid', '')->assertViewHas('showCid', false);

    // Then their role is given private details, and they save: the blank CID they never saw is not sent.
    $grant('people.staff.private');
    ActsInSchool::signedIn($a, $principal);
    // Karma holds no role, so the form asks first (browser test M13).
    $form->set('qualifications', 'B.Ed')->call('save')->call('confirmNoRole');
    $form->assertHasNoErrors();
    expect(storedProfile($a, $staff)->cid)->toBe('11501001234')
        ->and(storedProfile($a, $staff)->qualifications)->toBe('B.Ed');

    // A form opened now loads it, and sends it.
    $form = Livewire::test(Form::class, ['staff' => $staff])->assertSet('cid', '11501001234')->set('cid', '11505556667')->call('save')->call('confirmNoRole');
    $form->assertHasNoErrors();
    expect(storedProfile($a, $staff)->cid)->toBe('11505556667');
});
