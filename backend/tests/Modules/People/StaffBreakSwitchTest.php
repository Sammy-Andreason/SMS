<?php

declare(strict_types=1);

use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Livewire\Staff\Form as StaffForm;
use App\Modules\People\Livewire\Staff\Show as StaffShow;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBreakSwitch;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
    // Whoever holds a role needs an email (SmsSwitch): a new record with a role and none given gets one of its own.
    if ($staff === null && ($data['roles'] ?? []) !== [] && ! array_key_exists('email', $data)) {
        $data['email'] = Str::lower((string) Str::ulid()).'@example.com';
    }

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
    $add->set('name', 'Karma')->set('email', 'karma@example.com')->set('roles', [breakRoleId($a, Role::Facilitator)])->call('save')->assertHasNoErrors();
    Livewire::test(StaffForm::class)->set('name', 'Deki')->set('email', 'deki@example.com')->set('roles', [breakRoleId($a, Role::Accountant)])->call('save')->assertHasNoErrors();
    // Adding with the choice made: it wins over the roles.
    Livewire::test(StaffForm::class)->set('name', 'Sonam')->set('email', 'sonam@example.com')->set('roles', [breakRoleId($a, Role::Facilitator)])->set('worksDuringBreaks', '1')->call('save')->assertHasNoErrors();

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
        ->and(inSchool($a, fn (): ?string => auditTrail($facilitator->id)[1]->reason))->toBe('Default set from roles (staff working calendar)')
        ->and(count(auditTextIn($a, $principal->id)))->toBe(1);

    // Run again, it changes nothing more.
    $migration->up();
    expect(count(auditTextIn($a, $facilitator->id)))->toBe(2);

    // The column itself: never null, yes unless said.
    expect(dbRow("select is_nullable, column_default from information_schema.columns where table_name = 'staff' and column_name = 'works_during_breaks'"))
        ->toBe(['is_nullable' => 'NO', 'column_default' => 'true']);
});

/**
 * $staff's history of the switch, oldest first, as "day value".
 *
 * @return list<string>
 */
function breakHistory(School $school, Staff $staff): array
{
    return inSchool($school, fn (): array => array_values(StaffBreakSwitch::query()->where('staff_id', $staff->id)->orderBy('effective_from')->orderBy('id')->get()
        ->map(fn (StaffBreakSwitch $row): string => $row->effective_from->toDateString().' '.($row->works_during_breaks ? 'yes' : 'no'))->all()));
}

it('writes each setting of the switch to its history: a new person\'s from today or a joining date still to come, a change from today', function (): void {
    [$a] = twoSchools();
    // Wednesday 10 March 2027, 22:00 UTC: already Thursday 11 March in the school.
    Carbon::setTestNow('2027-03-10 22:00:00');

    $joined = saveBreakStaff($a, ['name' => 'Deki', 'roles' => [], 'joined_on' => '2027-01-04']);
    $undated = saveBreakStaff($a, ['name' => 'Karma', 'roles' => ['facilitator']]);
    $later = saveBreakStaff($a, ['name' => 'Sonam', 'roles' => [], 'joined_on' => '2027-04-01', 'works_during_breaks' => false]);
    // A joining date already past does not date the first row: today does, so no past day changes.
    expect(breakHistory($a, $joined))->toBe(['2027-03-11 yes'])
        ->and(breakHistory($a, $undated))->toBe(['2027-03-11 no'])
        ->and(breakHistory($a, $later))->toBe(['2027-04-01 no']);

    // A change is in force from the school's today, whatever the joining date; the record holds the value now.
    Carbon::setTestNow('2027-03-15 04:00:00');
    saveBreakStaff($a, ['works_during_breaks' => false], $joined);
    saveBreakStaff($a, ['works_during_breaks' => true], $later);
    expect(breakHistory($a, $joined))->toBe(['2027-03-11 yes', '2027-03-15 no'])
        // Sonam's first row is still to come: her change is dated with it, and wins it, so it holds from then on.
        ->and(breakHistory($a, $later))->toBe(['2027-04-01 no', '2027-04-01 yes'])
        ->and(worksBreaks($a, $joined))->toBeFalse()
        ->and(worksBreaks($a, $later))->toBeTrue();

    // The value already stored, a save that does not say, and a change of roles write nothing.
    Carbon::setTestNow('2027-03-16 04:00:00');
    saveBreakStaff($a, ['works_during_breaks' => '0'], $joined);
    saveBreakStaff($a, ['name' => 'Deki Wangmo', 'email' => 'deki@example.com', 'roles' => ['facilitator'], 'joined_on' => '2027-01-11'], $joined);
    saveBreakStaff($a, ['works_during_breaks' => ''], $joined);
    expect(breakHistory($a, $joined))->toBe(['2027-03-11 yes', '2027-03-15 no']);

    // A model that is out of date does not hide a change: the stored value is what a save is compared with.
    $stale = inSchool($a, fn (): Staff => Staff::query()->findOrFail($joined->id));
    saveBreakStaff($a, ['works_during_breaks' => true], $joined);
    saveBreakStaff($a, ['works_during_breaks' => false], $stale);
    expect(breakHistory($a, $joined))->toBe(['2027-03-11 yes', '2027-03-15 no', '2027-03-16 yes', '2027-03-16 no'])
        ->and(worksBreaks($a, $joined))->toBeFalse();

    Carbon::setTestNow();
});

it('writes the stored value again when a first row still to come is left behind by an earlier joining date', function (): void {
    [$a] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    $add = fn (string $name, bool $works): Staff => saveBreakStaff($a, ['name' => $name, 'roles' => [], 'joined_on' => '2027-04-01', 'works_during_breaks' => $works]);
    [$sooner, $past, $cleared, $off, $same, $later, $both] = [$add('A', true), $add('B', true), $add('C', true), $add('D', false), $add('E', true), $add('F', true), $add('G', false)];

    Carbon::setTestNow('2027-03-15 04:00:00');
    saveBreakStaff($a, ['joined_on' => '2027-03-23'], $sooner);
    saveBreakStaff($a, ['joined_on' => '2027-03-01'], $past);
    saveBreakStaff($a, ['joined_on' => ''], $cleared);
    saveBreakStaff($a, ['joined_on' => '2027-03-23'], $off);
    // A save that leaves the joining date, one that moves it later, and one that moves it to today exactly.
    saveBreakStaff($a, ['name' => 'E again'], $same);
    saveBreakStaff($a, ['joined_on' => '2027-04-05'], $later);
    // The switch changed in the same save: the change is dated with the first row, and the new value holds from the new date.
    saveBreakStaff($a, ['joined_on' => '2027-03-23', 'works_during_breaks' => true], $both);

    expect(breakHistory($a, $sooner))->toBe(['2027-03-23 yes', '2027-04-01 yes'])
        ->and(breakHistory($a, $past))->toBe(['2027-03-15 yes', '2027-04-01 yes'])
        ->and(breakHistory($a, $cleared))->toBe(['2027-03-15 yes', '2027-04-01 yes'])
        ->and(breakHistory($a, $off))->toBe(['2027-03-23 no', '2027-04-01 no'])
        ->and(breakHistory($a, $same))->toBe(['2027-04-01 yes'])
        ->and(breakHistory($a, $later))->toBe(['2027-04-01 yes'])
        ->and(breakHistory($a, $both))->toBe(['2027-03-23 yes', '2027-04-01 no', '2027-04-01 yes']);

    // Saved again, nothing more is written; nor when the first row is dated today exactly.
    saveBreakStaff($a, ['joined_on' => '2027-03-20'], $sooner);
    saveBreakStaff($a, ['joined_on' => '2027-03-02'], $past);
    expect(breakHistory($a, $sooner))->toBe(['2027-03-20 yes', '2027-03-23 yes', '2027-04-01 yes'])
        ->and(breakHistory($a, $past))->toBe(['2027-03-15 yes', '2027-04-01 yes']);

    Carbon::setTestNow();
});

it('keeps the history insert-only, and the switch out of a plain fill', function (): void {
    [$a] = twoSchools();
    $staff = saveBreakStaff($a, ['name' => 'Deki', 'roles' => []]);
    $row = inSchool($a, fn (): StaffBreakSwitch => StaffBreakSwitch::query()->where('staff_id', $staff->id)->sole());

    inSchool($a, function () use ($row, $staff): void {
        expect(fn () => DB::transaction(fn () => $row->update(['works_during_breaks' => false])))->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => $row->delete()))->toThrow(QueryException::class);

        // The record's value is SaveStaff's alone to set: a fill leaves it.
        Staff::query()->findOrFail($staff->id)->update(['works_during_breaks' => false]);
    });

    expect(worksBreaks($a, $staff))->toBeTrue()
        ->and(breakHistory($a, $staff))->toHaveCount(1);
});

it('gives every staff member already there a first history row, in force from the day the migration runs', function (): void {
    [$a, $b] = twoSchools();
    Carbon::setTestNow('2027-03-10 22:00:00');
    // As the rows stood after the default was set and before the history: no row for anyone.
    $office = inSchool($a, fn (): Staff => Staff::factory()->withoutBreakSwitch()->create(['joined_on' => '2025-02-03']));
    $facilitator = inSchool($a, fn (): Staff => Staff::factory()->withoutBreakSwitch()->create(['works_during_breaks' => false]));
    $archived = inSchool($a, fn (): Staff => Staff::factory()->withoutBreakSwitch()->create(['archived_at' => now()]));
    $other = inSchool($b, fn (): Staff => Staff::factory()->withoutBreakSwitch()->create(['works_during_breaks' => false]));
    // Someone added since, with a history of their own.
    $added = saveBreakStaff($a, ['name' => 'New', 'roles' => [], 'joined_on' => '2027-03-01']);
    expect(breakHistory($a, $office))->toBe([]);

    $migration = require base_path('app/Modules/People/Database/Migrations/2027_01_27_000005_start_the_break_switch_history.php');
    if (! $migration instanceof Migration || ! method_exists($migration, 'up')) {
        throw new LogicException('Not a migration.');
    }
    $migration->up();
    // Run again, it adds nothing.
    $migration->up();

    // The school's today, 11 March, not the joining date: before it everyone followed the school days.
    expect(breakHistory($a, $office))->toBe(['2027-03-11 yes'])
        ->and(breakHistory($a, $facilitator))->toBe(['2027-03-11 no'])
        ->and(breakHistory($a, $archived))->toBe(['2027-03-11 yes'])
        ->and(breakHistory($b, $other))->toBe(['2027-03-11 no'])
        ->and(breakHistory($a, $added))->toBe(['2027-03-11 yes']);

    Carbon::setTestNow();
});
