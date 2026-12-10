<?php

declare(strict_types=1);

use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// These run as sms_app (the default connection): the real application role, subject to the policy.

it('keeps a school\'s roles and their permissions from another school, through Eloquent and raw SQL', function (): void {
    [$a, $b] = quietSchools();
    $current = app(CurrentSchool::class);

    $current->set($a);
    $role = SchoolRole::factory()->create(['name' => 'Website editor']);
    SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => 'school.structure.view', 'granted' => true]);
    expect(SchoolRole::count())->toBe(1)
        ->and($role->grantedKeys())->toBe(['school.structure.view']);

    $current->set($b);
    expect(SchoolRole::count())->toBe(0)
        ->and(SchoolRolePermission::count())->toBe(0)
        ->and(dbRows('select * from school_roles'))->toBe([])
        ->and(dbRows('select * from school_role_permissions'))->toBe([]);
});

it('refuses a role or a permission row written with another school\'s school_id', function (): void {
    [$a, $b] = quietSchools();
    $current = app(CurrentSchool::class);
    $current->set($a);
    $role = SchoolRole::factory()->create();

    $smuggledRole = fn () => DB::transaction(fn () => DB::table('school_roles')->insert([
        'id' => (string) Str::uuid7(),
        'school_id' => $b->id,
        'name' => 'Smuggled',
    ]));
    $smuggledPermission = fn () => DB::transaction(fn () => DB::table('school_role_permissions')->insert([
        'id' => (string) Str::uuid7(),
        'school_id' => $b->id,
        'role_id' => $role->id,
        'permission' => 'school.structure.view',
        'granted' => true,
    ]));

    expect($smuggledRole)->toThrow(QueryException::class, 'row-level security')
        ->and($smuggledPermission)->toThrow(QueryException::class, 'row-level security');
});

it('refuses a permission row whose role belongs to another school', function (): void {
    [$a, $b] = quietSchools();
    $current = app(CurrentSchool::class);
    $current->set($b);
    $roleOfB = SchoolRole::factory()->create();
    $current->set($a);

    $write = fn () => DB::transaction(fn () => SchoolRolePermission::factory()->create([
        'role_id' => $roleOfB->id,
        'permission' => 'school.structure.view',
        'granted' => true,
    ]));

    expect($write)->toThrow(QueryException::class, 'foreign key');
});

it('allows one built-in role of each key per school and any number of custom roles', function (): void {
    [$a, $b] = quietSchools();
    $current = app(CurrentSchool::class);
    $current->set($a);

    SchoolRole::factory()->builtIn(Role::Principal)->create();
    SchoolRole::factory()->builtIn(Role::Accountant)->create();
    SchoolRole::factory()->count(3)->create();

    $second = fn () => DB::transaction(fn () => SchoolRole::factory()->builtIn(Role::Principal)->create(['name' => 'Second principal']));
    expect($second)->toThrow(QueryException::class, 'school_roles_school_id_built_in_unique');

    $current->set($b);
    SchoolRole::factory()->builtIn(Role::Principal)->create();

    $current->set($a);
    expect(SchoolRole::count())->toBe(5)
        ->and(SchoolRole::query()->whereNull('built_in')->count())->toBe(3)
        ->and(SchoolRole::query()->where('built_in', Role::Principal->value)->sole()->isBuiltIn())->toBeTrue()
        ->and(SchoolRole::query()->whereNull('built_in')->firstOrFail()->isBuiltIn())->toBeFalse();
});

it('refuses two roles with the same name in one school, also in another case', function (): void {
    [$a, $b] = quietSchools();
    $current = app(CurrentSchool::class);
    $current->set($a);
    SchoolRole::factory()->create(['name' => 'Editor']);

    $same = fn () => DB::transaction(fn () => SchoolRole::factory()->create(['name' => 'Editor']));
    $otherCase = fn () => DB::transaction(fn () => SchoolRole::factory()->create(['name' => 'editor']));

    expect($same)->toThrow(QueryException::class, 'school_roles_name_unique')
        ->and($otherCase)->toThrow(QueryException::class, 'school_roles_name_unique');

    // Another school may use the name.
    $current->set($b);
    expect(SchoolRole::factory()->create(['name' => 'editor'])->exists)->toBeTrue();
});

it('refuses changing built_in on a saved role', function (): void {
    [$a] = quietSchools();
    app(CurrentSchool::class)->set($a);
    $builtIn = SchoolRole::factory()->builtIn(Role::Librarian)->create();
    $custom = SchoolRole::factory()->create();

    $change = fn () => DB::transaction(fn () => DB::table('school_roles')->where('id', $builtIn->id)->update(['built_in' => Role::Principal->value]));
    $clear = fn () => DB::transaction(fn () => DB::table('school_roles')->where('id', $builtIn->id)->update(['built_in' => null]));
    $promote = fn () => DB::transaction(fn () => DB::table('school_roles')->where('id', $custom->id)->update(['built_in' => Role::SchoolAdmin->value]));

    expect($change)->toThrow(QueryException::class, 'school_roles_immutable')
        ->and($clear)->toThrow(QueryException::class, 'school_roles_immutable')
        ->and($promote)->toThrow(QueryException::class, 'school_roles_immutable')
        ->and($builtIn->refresh()->built_in)->toBe(Role::Librarian)
        ->and($custom->refresh()->built_in)->toBeNull();

    // The rest of the role still changes.
    $builtIn->update(['name' => 'Library keeper', 'description' => 'Looks after the books']);
    expect($builtIn->refresh()->name)->toBe('Library keeper');
});

it('lists a role\'s granted keys sorted, leaving out the ones taken away', function (): void {
    [$a] = quietSchools();
    app(CurrentSchool::class)->set($a);
    $role = SchoolRole::factory()->create();

    foreach (['school.structure.view' => true, 'people.staff.view' => true, 'people.student.view' => false] as $permission => $granted) {
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => $permission, 'granted' => $granted]);
    }

    expect($role->grantedKeys())->toBe(['people.staff.view', 'school.structure.view'])
        ->and($role->permissions()->count())->toBe(3)
        ->and($role->permissions()->firstOrFail()->role()->sole()->is($role))->toBeTrue();
});

it('gives nothing for another school\'s role id when the grants of a set of roles are read', function (): void {
    [$a, $b] = twoSchools();
    $theirs = inSchool($b, function (): array {
        $custom = SchoolRole::factory()->create(['name' => 'Their editor']);
        SchoolRolePermission::factory()->create(['role_id' => $custom->id, 'permission' => 'ledger.journal.post']);

        return [$custom->id, app(SchoolRoles::class)->builtIn(Role::SchoolAdmin)->id];
    });
    $ours = inSchool($a, fn (): string => app(SchoolRoles::class)->builtIn(Role::Librarian)->id);

    expect(inSchool($a, fn (): array => app(SchoolRoles::class)->grantsOf($theirs)))->toBe(['builtIns' => [], 'permissions' => []])
        ->and(inSchool($a, fn (): array => app(SchoolRoles::class)->grantsOf([...$theirs, $ours])))
        ->toBe(inSchool($a, fn (): array => app(SchoolRoles::class)->grantsOf([$ours])))
        ->and(inSchool($a, fn (): array => app(SchoolRoles::class)->grantsOf([$ours])['builtIns']))->toBe([Role::Librarian]);
});

it('keeps a permission row on its role and key for life; only granted changes', function (): void {
    [$a] = quietSchools();
    app(CurrentSchool::class)->set($a);
    $role = SchoolRole::factory()->create();
    $other = SchoolRole::factory()->create();
    $row = SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => 'people.student.view']);

    $move = fn () => DB::transaction(fn () => DB::table('school_role_permissions')->where('id', $row->id)->update(['role_id' => $other->id]));
    $rename = fn () => DB::transaction(fn () => DB::table('school_role_permissions')->where('id', $row->id)->update(['permission' => 'ledger.journal.post']));

    expect($move)->toThrow(QueryException::class, 'school_role_permissions_immutable')
        ->and($rename)->toThrow(QueryException::class, 'school_role_permissions_immutable');

    $row->update(['granted' => false]);
    expect($row->refresh()->only(['role_id', 'permission', 'granted']))->toBe(['role_id' => $role->id, 'permission' => 'people.student.view', 'granted' => false]);
});

it('refuses a blank role name in the database too', function (): void {
    [$a] = quietSchools();
    app(CurrentSchool::class)->set($a);

    foreach (['', '   '] as $name) {
        expect(fn () => DB::transaction(fn () => SchoolRole::factory()->create(['name' => $name])))->toThrow(QueryException::class, 'school_roles_name_not_blank');
    }
});
