<?php

declare(strict_types=1);

use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Livewire\Staff\Form as StaffForm;
use App\Modules\People\Livewire\Staff\Show as StaffShow;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Migrations\Migration;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

/*
 * "Works during student breaks" on the staff record (design 2026-12-18): yes for staff who hold no facilitator role,
 * no for those who do, unless the office says otherwise; audited like any other change to the record.
 */

afterEach(function (): void {
    ActsInSchool::none();
});

/** @param  array<string, mixed>  $data */
function saveBreakStaff(School $school, array $data, ?Staff $staff = null): Staff
{
    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle($data, $staff));
}

function worksBreaks(School $school, Staff $staff): bool
{
    return inSchool($school, fn (): bool => dbRow('select works_during_breaks from staff where id = ?', [$staff->id])['works_during_breaks'] === true);
}

/**
 * The refusal of a save, as "field: message key", or null when it went through.
 *
 * @param  array<string, mixed>  $data
 */
function breakRefusal(School $school, array $data, ?Staff $staff = null): ?string
{
    try {
        saveBreakStaff($school, $data, $staff);
    } catch (FieldError $e) {
        return $e->field.': '.$e->messageKey;
    }

    return null;
}

function breakRoleId(School $school, Role $role): string
{
    return inSchool($school, fn (): string => app(SchoolRoles::class)->builtIn($role)->id);
}

it('defaults a new staff member to yes, and to no when they hold the facilitator role', function (): void {
    [$a] = twoSchools();
    $custom = inSchool($a, fn (): SchoolRole => SchoolRole::factory()->create(['name' => 'Counsellor']));

    expect(worksBreaks($a, saveBreakStaff($a, ['name' => 'No role', 'roles' => []])))->toBeTrue()
        ->and(worksBreaks($a, saveBreakStaff($a, ['name' => 'No roles key'])))->toBeTrue()
        ->and(worksBreaks($a, saveBreakStaff($a, ['name' => 'Accounts', 'roles' => ['accountant']])))->toBeTrue()
        ->and(worksBreaks($a, saveBreakStaff($a, ['name' => 'Custom', 'roles' => [$custom->id]])))->toBeTrue()
        ->and(worksBreaks($a, saveBreakStaff($a, ['name' => 'Facilitator', 'roles' => ['facilitator']])))->toBeFalse()
        // The facilitator role decides wherever it comes in the list.
        ->and(worksBreaks($a, saveBreakStaff($a, ['name' => 'Both', 'roles' => ['librarian', 'facilitator']])))->toBeFalse()
        ->and(worksBreaks($a, saveBreakStaff($a, ['name' => 'Both again', 'roles' => ['facilitator', 'principal']])))->toBeFalse()
        // A blank value is "not said": the roles decide.
        ->and(worksBreaks($a, saveBreakStaff($a, ['name' => 'Blank', 'roles' => ['facilitator'], 'works_during_breaks' => ''])))->toBeFalse()
        ->and(worksBreaks($a, saveBreakStaff($a, ['name' => 'Null', 'roles' => [], 'works_during_breaks' => null])))->toBeTrue();

    // A row written with no value at all (a seeder, a factory) is a yes.
    expect(worksBreaks($a, inSchool($a, fn (): Staff => Staff::factory()->create())))->toBeTrue();
});

it('saves what the office says over the default, leaves it alone when a change does not say, and refuses anything else', function (): void {
    [$a] = twoSchools();

    $facilitator = saveBreakStaff($a, ['name' => 'Karma', 'roles' => ['facilitator'], 'works_during_breaks' => true]);
    $clerk = saveBreakStaff($a, ['name' => 'Deki', 'roles' => ['accountant'], 'works_during_breaks' => '0']);
    expect(worksBreaks($a, $facilitator))->toBeTrue()
        ->and(worksBreaks($a, $clerk))->toBeFalse();

    // A change that does not say, or says blank, leaves it, whatever happens to the roles.
    saveBreakStaff($a, ['name' => 'Karma Dorji', 'roles' => ['facilitator', 'librarian']], $facilitator);
    saveBreakStaff($a, ['roles' => ['facilitator'], 'works_during_breaks' => ''], $clerk);
    expect(worksBreaks($a, $facilitator))->toBeTrue()
        ->and(worksBreaks($a, $clerk))->toBeFalse();

    saveBreakStaff($a, ['works_during_breaks' => false], $facilitator);
    saveBreakStaff($a, ['works_during_breaks' => '1'], $clerk);
    expect(worksBreaks($a, $facilitator))->toBeFalse()
        ->and(worksBreaks($a, $clerk))->toBeTrue();

    expect(breakRefusal($a, ['works_during_breaks' => 'sometimes'], $clerk))->toBe('works_during_breaks: people.staff.works_during_breaks_invalid')
        ->and(breakRefusal($a, ['name' => 'New', 'roles' => [], 'works_during_breaks' => 2]))->toBe('works_during_breaks: people.staff.works_during_breaks_invalid')
        ->and(__('people.staff.works_during_breaks_invalid'))->toBe('Choose yes or no.')
        ->and(inSchool($a, fn (): int => Staff::query()->count()))->toBe(2);
});

it('audits a change of the switch like any other change to the record', function (): void {
    [$a] = twoSchools();
    $staff = saveBreakStaff($a, ['name' => 'Deki', 'roles' => []]);
    saveBreakStaff($a, ['works_during_breaks' => false], $staff);
    // Said again, it is no change.
    saveBreakStaff($a, ['works_during_breaks' => '0'], $staff);

    $trail = auditTextIn($a, $staff->id);
    expect($trail)->toHaveCount(2)
        ->and($trail[1])->toBe('people.staff.updated [{"works_during_breaks":true},{"works_during_breaks":false}]');
});

it('offers the switch on the add form with "by their roles" first, and yes or no on the edit form', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    // Adding: left as it opens, the roles decide.
    $add = Livewire::test(StaffForm::class)
        ->assertSet('worksDuringBreaks', '')
        ->assertSee(__('people.staff.works_during_breaks'))
        ->assertSee(__('people.staff.works_during_breaks_hint'))
        ->assertSee(__('people.staff.works_during_breaks_by_roles'));
    expect($add->viewData('breakOptions'))->toBe(['1' => 'Yes', '0' => 'No']);
    $add->set('name', 'Karma')->set('roles', [breakRoleId($a, Role::Facilitator)])->call('save')->assertHasNoErrors();
    Livewire::test(StaffForm::class)->set('name', 'Deki')->set('roles', [breakRoleId($a, Role::Accountant)])->call('save')->assertHasNoErrors();
    // Adding with the choice made: it wins over the roles.
    Livewire::test(StaffForm::class)->set('name', 'Sonam')->set('roles', [breakRoleId($a, Role::Facilitator)])->set('worksDuringBreaks', '1')->call('save')->assertHasNoErrors();

    $stored = fn (string $name): Staff => Staff::query()->where('name', $name)->firstOrFail();
    expect($stored('Karma')->works_during_breaks)->toBeFalse()
        ->and($stored('Deki')->works_during_breaks)->toBeTrue()
        ->and($stored('Sonam')->works_during_breaks)->toBeTrue();

    // Editing: what is stored, with no "by their roles"; changed and saved.
    Livewire::test(StaffForm::class, ['staff' => $stored('Karma')])
        ->assertSet('worksDuringBreaks', '0')
        ->assertDontSee(__('people.staff.works_during_breaks_by_roles'))
        ->set('worksDuringBreaks', '1')
        ->call('save')
        ->assertHasNoErrors();
    Livewire::test(StaffForm::class, ['staff' => $stored('Deki')])
        ->assertSet('worksDuringBreaks', '1')
        ->set('worksDuringBreaks', 'maybe')
        ->call('save')
        ->assertHasErrors('worksDuringBreaks');

    expect($stored('Karma')->works_during_breaks)->toBeTrue()
        ->and($stored('Deki')->works_during_breaks)->toBeTrue();
});

it('shows the switch on the staff record', function (): void {
    [$a] = twoSchools();
    $yes = saveBreakStaff($a, ['name' => 'Deki', 'roles' => []]);
    $no = saveBreakStaff($a, ['name' => 'Karma', 'roles' => ['facilitator']]);
    ActsInSchool::setupAdmin($a);

    Livewire::test(StaffShow::class, ['staff' => $yes])->assertSeeInOrder([__('people.staff.works_during_breaks'), 'Yes']);
    Livewire::test(StaffShow::class, ['staff' => $no])->assertSeeInOrder([__('people.staff.works_during_breaks'), 'No']);
});

it('sets the switch of the staff already there: no for holders of the facilitator role, in every school, audited', function (): void {
    [$a, $b] = twoSchools();
    $make = fn (School $school, string $name, array $roles): Staff => inSchool($school, function () use ($name, $roles): Staff {
        // As the rows stood before the switch: every one a yes, whatever its roles.
        $staff = Staff::factory()->create(['name' => $name]);
        foreach ($roles as $role) {
            StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);
        }

        return $staff;
    });
    $facilitator = $make($a, 'Karma', [Role::Facilitator]);
    $both = $make($a, 'Sonam', [Role::Librarian, Role::Facilitator]);
    $principal = $make($a, 'Pema', [Role::Principal]);
    $none = $make($a, 'Tshering', []);
    $custom = inSchool($a, function (): Staff {
        $staff = Staff::factory()->create(['name' => 'Custom']);
        StaffRole::factory()->forRole(SchoolRole::factory()->create(['name' => 'Counsellor']))->create(['staff_id' => $staff->id]);

        return $staff;
    });
    $archived = inSchool($a, function (): Staff {
        $staff = Staff::factory()->create(['name' => 'Gone', 'archived_at' => now()]);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Facilitator]);

        return $staff;
    });
    $other = $make($b, 'Other school', [Role::Facilitator]);

    $migration = require base_path('app/Modules/People/Database/Migrations/2027_01_27_000003_set_works_during_breaks_from_roles.php');
    if (! $migration instanceof Migration || ! method_exists($migration, 'up')) {
        throw new LogicException('Not a migration.');
    }
    $migration->up();

    expect(worksBreaks($a, $facilitator))->toBeFalse()
        ->and(worksBreaks($a, $both))->toBeFalse()
        ->and(worksBreaks($a, $archived))->toBeFalse()
        ->and(worksBreaks($b, $other))->toBeFalse()
        ->and(worksBreaks($a, $principal))->toBeTrue()
        ->and(worksBreaks($a, $none))->toBeTrue()
        ->and(worksBreaks($a, $custom))->toBeTrue()
        ->and(auditTextIn($a, $facilitator->id))->toContain('people.staff.updated [{"works_during_breaks":true},{"works_during_breaks":false}]')
        ->and(count(auditTextIn($a, $principal->id)))->toBe(1);

    // Run again, it changes nothing more.
    $migration->up();
    expect(count(auditTextIn($a, $facilitator->id)))->toBe(2);

    // The column itself: never null, yes unless said.
    expect(dbRow("select is_nullable, column_default from information_schema.columns where table_name = 'staff' and column_name = 'works_during_breaks'"))
        ->toBe(['is_nullable' => 'NO', 'column_default' => 'true']);
});
