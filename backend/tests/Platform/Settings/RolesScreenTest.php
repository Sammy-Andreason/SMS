<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Actions\SaveSchoolRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\Livewire\RoleForm;
use App\Platform\Settings\Livewire\Roles;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Table\TableView;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

afterEach(function (): void {
    ActsInSchool::none();
});

/** The built-in $role of the current school. */
function rsBuiltIn(Role $role): SchoolRole
{
    return app(SchoolRoles::class)->builtIn($role);
}

/**
 * Makes a custom role in the current school through the Action (a school admin must be signed in).
 *
 * @param  list<string>  $ticks
 */
function rsCustom(string $name, array $ticks = []): SchoolRole
{
    return app(SaveSchoolRole::class)->handle(['name' => $name, 'permissions' => $ticks]);
}

/** Gives $role to a new staff member of the current school, archived or not. */
function rsHold(SchoolRole $role, bool $archived = false): void
{
    $staff = Staff::factory()->create(['archived_at' => $archived ? now() : null]);
    StaffRole::factory()->forRole($role)->create(['staff_id' => $staff->id]);
}

/**
 * The stored decisions of $role: permission => granted, sorted by permission.
 *
 * @return array<string, bool>
 */
function rsRows(SchoolRole $role): array
{
    /** @var array<string, bool> $rows */
    $rows = SchoolRolePermission::query()->where('role_id', $role->id)->orderBy('permission')->pluck('granted', 'permission')->all();

    return $rows;
}

/**
 * The Roles list as it shows: each row's cells by column key, and the row actions it offers.
 *
 * @return list<array{cells: array<string, string>, actions: list<string>}>
 */
function rsListed(mixed $table): array
{
    if (! $table instanceof TableView) {
        throw new LogicException('The Roles screen gave no table.');
    }
    $rows = [];
    foreach ($table->rows as $row) {
        $cells = [];
        foreach ($table->columns as $column) {
            $cells[$column->key] = $column->text($row);
        }
        $rows[] = ['cells' => $cells, 'actions' => array_map(fn ($action): string => $action->key, $table->actionsFor($row))];
    }

    return $rows;
}

/** The pair line of the money warning, as the form shows it. */
function rsPair(string $maker, string $approver): string
{
    $labels = app(PermissionRegistry::class)->permissions();

    return (string) __('settings.roles.money_warning_pair', ['maker' => __($labels[$maker]), 'approver' => __($labels[$approver])]);
}

it('lists the school\'s roles with how many active people hold each', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    $zebra = rsCustom('Zebra keeper');
    $website = rsCustom('Website editor', ['people.student.view']);
    rsHold($website);
    rsHold($website);
    rsHold($website, archived: true);
    rsHold(rsBuiltIn(Role::Facilitator));

    $listed = rsListed(Livewire::test(Roles::class)->assertOk()->assertSee(__('settings.roles.title'))->viewData('table'));

    $builtIns = array_map(fn (Role $role): string => rsBuiltIn($role)->name, Role::staff());
    // Built-in roles first in Role order, then the school's own by name.
    expect(array_map(fn (array $row): string => $row['cells']['name'], $listed))->toBe([...$builtIns, 'Website editor', 'Zebra keeper']);

    $byName = array_column(array_map(fn (array $row): array => [$row['cells']['name'], $row['cells']], $listed), 1, 0);
    expect($byName['Website editor']['people'])->toBe('2')
        ->and($byName['Zebra keeper']['people'])->toBe('0')
        ->and($byName[rsBuiltIn(Role::SchoolAdmin)->name]['people'])->toBe('1')
        ->and($byName[rsBuiltIn(Role::Facilitator)->name]['people'])->toBe('1')
        ->and($byName[rsBuiltIn(Role::Principal)->name]['built_in'])->toBe(__('settings.roles.built_in'))
        ->and($byName['Website editor']['built_in'])->toBe('')
        ->and($zebra->exists)->toBeTrue();
});

it('shows the Roles tab and opens the screens only for the school admin', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $role = inSchool($a, fn (): SchoolRole => SchoolRole::factory()->create(['name' => 'Website editor']));
    $paths = ["/s/{$a->slug}/settings/roles", "/s/{$a->slug}/settings/roles/create", "/s/{$a->slug}/settings/roles/{$role->id}/edit"];

    foreach ($paths as $path) {
        http()->actingAs($admin)->get($path)->assertOk();
    }
    // The tab sits after Money on the admin's settings screens.
    http()->actingAs($admin)->get("/s/{$a->slug}/settings/school")->assertOk()
        ->assertSeeInOrder([__('settings.tabs.money'), __('settings.tabs.roles')])
        ->assertSee(route('platform.settings.roles', ['school' => $a]), false);

    foreach ([Role::Principal, Role::Accountant, Role::Facilitator, Role::Librarian, Role::Support] as $other) {
        $user = ActsInSchool::userWithRole($a, $other);
        foreach ($paths as $path) {
            http()->actingAs($user)->get($path)->assertForbidden();
        }
    }

    // The principal opens Money settings, and sees no Roles tab there.
    http()->actingAs(ActsInSchool::userWithRole($a, Role::Principal))->get("/s/{$a->slug}/settings/money")->assertOk()
        ->assertDontSee(route('platform.settings.roles', ['school' => $a]), false);
});

it('creates a role from grouped ticks and shows it in the list', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    $form = Livewire::test(RoleForm::class);
    $form->assertOk()
        ->assertSee(__('settings.roles.add'))
        ->assertSeeInOrder([__('settings.roles.group.platform'), __('settings.roles.group.banking'), __('settings.roles.group.fees'), __('settings.roles.group.ledger'), __('settings.roles.group.payables'), __('settings.roles.group.people'), __('settings.roles.group.school')])
        ->assertSee(__('permission.fees.approve_all'))
        // school.roles.manage is offered on the school admin role alone; the derived and every-role keys never.
        ->assertDontSeeHtml('value="school.roles.manage"')
        ->assertDontSeeHtml('value="approvals.view"')
        ->assertDontSeeHtml('value="platform.files.download"')
        ->assertDontSeeHtml('value="fees.cancellation.approve"')
        ->assertSeeHtml('wire:model.live="permissions"');

    $form->set('name', '  Website editor ')->set('description', 'Keeps the school website up to date.')
        ->set('permissions', ['people.student.view', 'fees.concession.approve'])
        ->call('save')
        ->assertHasNoErrors();
    $form->assertRedirect(route('platform.settings.roles', ['school' => $a]));

    $role = SchoolRole::query()->where('name', 'Website editor')->firstOrFail();
    expect($role->description)->toBe('Keeps the school website up to date.')
        ->and($role->isBuiltIn())->toBeFalse()
        // The one Fees approve tick stands for the five; approvals.view follows; every staff role downloads files.
        ->and($role->grantedKeys())->toBe([
            'approvals.view', 'fees.cancellation.approve', 'fees.concession.approve', 'fees.deposit.approve', 'fees.refund.approve', 'fees.writeoff.approve',
            'leave.request.create', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view',
            'staff.attendance.check_in',
        ]);

    Livewire::test(Roles::class)->assertSee('Website editor')->assertSee('Keeps the school website up to date.');

    // Reopened, the form shows the ticks back; unticking stores false and keeps the row (the sync reads a missing row
    // as never decided and would grant it again).
    Livewire::test(RoleForm::class, ['role' => $role])
        ->assertSet('name', 'Website editor')
        ->assertSet('permissions', ['fees.concession.approve', 'people.student.view'])
        ->set('permissions', ['people.student.view'])
        ->call('save')
        ->assertHasNoErrors();

    // Every other tick left off is stored false too (R29); only the ticked and every role's are true.
    expect(array_intersect_key(rsRows($role), array_flip(['approvals.view', 'fees.cancellation.approve', 'fees.concession.approve', 'fees.refund.approve', 'fees.writeoff.approve', 'people.student.view', 'platform.files.download'])))->toBe([
        'approvals.view' => false, 'fees.cancellation.approve' => false, 'fees.concession.approve' => false, 'fees.refund.approve' => false,
        'fees.writeoff.approve' => false, 'people.student.view' => true, 'platform.files.download' => true,
    ])
        ->and(array_keys(array_filter(rsRows($role))))->toBe(['leave.request.create', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'staff.attendance.check_in'])
        ->and(rsRows($role))->toHaveKey('school.class.manage', false);

    // A refusal shows on the form, and nothing is saved.
    $taken = Livewire::test(RoleForm::class)->set('name', 'website EDITOR')->call('save');
    $taken->assertHasErrors('name');
    $taken->assertNoRedirect();
    Livewire::test(RoleForm::class)->set('name', 'Odd one')->set('permissions', ['school.roles.manage'])->call('save')
        ->assertSee(__('settings.roles.permission_invalid'))->assertNoRedirect();
    expect(SchoolRole::query()->where('name', 'Odd one')->exists())->toBeFalse();
});

it('shows the school admin\'s locked ticks checked and disabled, and keeps them on save', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $admin = rsBuiltIn(Role::SchoolAdmin);

    $form = Livewire::test(RoleForm::class, ['role' => $admin])->assertOk()
        ->assertSee(__('settings.roles.locked_hint'));
    foreach (['school.roles.manage', 'people.staff.view', 'people.staff.manage'] as $key) {
        $form->assertSeeHtml('value="'.$key.'" checked disabled');
    }

    // Everything unticked, the locked keys sent away too: they stay.
    $form->set('permissions', [])->call('save')->assertHasNoErrors();

    expect($admin->grantedKeys())->toContain('school.roles.manage', 'people.staff.view', 'people.staff.manage')
        ->and($admin->grantedKeys())->not->toContain('settings.school.manage');

    // No other role shows a locked tick or the hint.
    Livewire::test(RoleForm::class, ['role' => rsBuiltIn(Role::Principal)])->assertDontSee(__('settings.roles.locked_hint'))
        ->assertDontSeeHtml('checked disabled');
});

it('warns, naming the pair, when a role holds bills entry and bills approval, and still saves', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    $form = Livewire::test(RoleForm::class);
    $form->assertDontSee(__('settings.roles.money_warning_title'))
        ->set('name', 'Bursar')
        ->set('permissions', ['payables.bill.manage', 'payables.bill.approve'])
        ->assertSee(__('settings.roles.money_warning_title'))
        ->assertSee(__('settings.roles.money_warning_body'))
        ->assertSee(rsPair('payables.bill.manage', 'payables.bill.approve'))
        ->call('save')
        ->assertHasNoErrors();
    $form->assertRedirect(route('platform.settings.roles', ['school' => $a]));

    expect(SchoolRole::query()->where('name', 'Bursar')->firstOrFail()->grantedKeys())->toContain('payables.bill.manage', 'payables.bill.approve');
});

it('warns about refunds, write-offs and cancellations when the one Fees approve tick is held with their request permissions', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    Livewire::test(RoleForm::class)
        ->set('permissions', ['fees.refund.request', 'fees.writeoff.request', 'fees.charge.adjust'])
        ->assertDontSee(__('settings.roles.money_warning_title'))
        ->set('permissions', ['fees.refund.request', 'fees.writeoff.request', 'fees.charge.adjust', 'fees.concession.approve'])
        ->assertSee(__('settings.roles.money_warning_title'))
        ->assertSee(rsPair('fees.charge.adjust', 'fees.cancellation.approve'))
        ->assertSee(rsPair('fees.writeoff.request', 'fees.writeoff.approve'))
        ->assertSee(rsPair('fees.refund.request', 'fees.refund.approve'))
        // Concessions are approved by the same tick, but nobody here enters them.
        ->assertDontSee(rsPair('fees.concession.manage', 'fees.concession.approve'));
});

it('saves the Principal role unchanged from its form without a refusal or a change', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $principal = rsBuiltIn(Role::Principal);
    $before = rsRows($principal);

    $form = Livewire::test(RoleForm::class, ['role' => $principal]);
    $form->assertSet('name', $principal->name)->call('save')->assertHasNoErrors();
    $form->assertRedirect(route('platform.settings.roles', ['school' => $a]));

    // What it holds is unchanged; each tick it was shown off is now recorded off (R29), with no summary event.
    $after = rsRows($principal);
    expect(array_filter($after))->toBe(array_filter($before))
        ->and(array_intersect_key($after, $before))->toBe($before)
        ->and(array_values(array_unique(array_diff_key($after, $before))))->toBe([false])
        ->and(AuditEvent::query()->where('action', SaveSchoolRole::AUDIT_ACTION)->where('subject_id', $principal->id)->exists())->toBeFalse();
});

it('refuses, in words, a save on a role someone else changed while the form was open', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $role = app(SaveSchoolRole::class)->handle(['name' => 'Website editor', 'permissions' => ['people.student.view']]);

    $form = Livewire::test(RoleForm::class, ['role' => $role]);
    app(SaveSchoolRole::class)->handle(['name' => 'Website editor', 'permissions' => ['people.student.view', 'school.structure.view']], $role);

    $form->set('permissions', ['people.student.view', 'school.class.manage'])->call('save')
        ->assertSee(__('settings.roles.changed'))->assertNoRedirect();
    expect($role->grantedKeys())->toBe(['leave.request.create', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in']);
});

it('shows no warning for a role holding only one side', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    Livewire::test(RoleForm::class)->set('permissions', ['payables.bill.manage'])->assertDontSee(__('settings.roles.money_warning_title'));
    Livewire::test(RoleForm::class)->set('permissions', ['payables.bill.approve'])->assertDontSee(__('settings.roles.money_warning_title'));
    // A crafted list neither breaks the form nor warns.
    Livewire::test(RoleForm::class)->set('permissions', [['payables.bill.manage'], 'payables.bill.approve', 'nope'])->assertOk()
        ->assertDontSee(__('settings.roles.money_warning_title'));
});

it('offers delete for a custom role nobody holds, and refuses it in words for a held one', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $free = rsCustom('Timetable keeper');
    $held = rsCustom('Website editor');
    rsHold($held, archived: true);

    $screen = Livewire::test(Roles::class);
    $actions = array_column(array_map(fn (array $row): array => [$row['cells']['name'], $row['actions']], rsListed($screen->viewData('table'))), 1, 0);
    expect($actions['Timetable keeper'])->toBe(['delete'])
        ->and($actions['Website editor'])->toBe(['delete'])
        ->and($actions[rsBuiltIn(Role::SchoolAdmin)->name])->toBe([])
        ->and($actions[rsBuiltIn(Role::Principal)->name])->toBe([]);

    // A built-in role cannot be deleted even by a crafted call.
    $screen->call('runRowAction', 'delete', rsBuiltIn(Role::Librarian)->id)->assertForbidden();

    Livewire::test(Roles::class)->call('askRowAction', 'delete', $held->id)->assertSee(__('settings.roles.delete_confirm'))
        ->call('confirmRowAction')
        ->assertSee(__('settings.roles.delete_held'));
    expect(SchoolRole::query()->find($held->id))->not->toBeNull();

    Livewire::test(Roles::class)->call('askRowAction', 'delete', $free->id)->call('confirmRowAction')->assertDontSee('Timetable keeper')
        ->assertHasNoErrors();
    expect(SchoolRole::query()->find($free->id))->toBeNull();
});

it('does not find another school\'s role', function (): void {
    [$a, $b] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $theirs = inSchool($b, fn (): SchoolRole => SchoolRole::factory()->create(['name' => 'Their role']));
    $theirAdmin = inSchool($b, fn (): SchoolRole => rsBuiltIn(Role::SchoolAdmin));

    http()->actingAs($admin)->get("/s/{$a->slug}/settings/roles/{$theirs->id}/edit")->assertNotFound();
    http()->actingAs($admin)->get("/s/{$a->slug}/settings/roles/{$theirAdmin->id}/edit")->assertNotFound();
    http()->actingAs($admin)->get("/s/{$a->slug}/settings/roles/not-a-uuid/edit")->assertNotFound();

    // Nor through the list's delete.
    ActsInSchool::signedIn($a, $admin);
    Livewire::test(Roles::class)->call('runRowAction', 'delete', $theirs->id)->assertNotFound();
    expect(inSchool($b, fn (): bool => SchoolRole::query()->whereKey($theirs->id)->exists()))->toBeTrue();
});

it('says facilitator, never the other word, and has every label in lang/en.json', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $role = inSchool($a, fn (): SchoolRole => SchoolRole::factory()->create(['name' => 'Website editor']));

    $pages = [
        http()->actingAs($admin)->get("/s/{$a->slug}/settings/roles")->assertOk()->assertSee('Facilitator')->getContent(),
        http()->actingAs($admin)->get("/s/{$a->slug}/settings/roles/create")->assertOk()->getContent(),
        http()->actingAs($admin)->get("/s/{$a->slug}/settings/roles/{$role->id}/edit")->assertOk()->getContent(),
        http()->actingAs($admin)->get("/s/{$a->slug}/settings/roles/".inSchool($a, fn (): string => rsBuiltIn(Role::SchoolAdmin)->id).'/edit')->assertOk()->getContent(),
    ];
    $word = 'teach'.'er';
    foreach ($pages as $html) {
        expect(mb_strtolower((string) $html))->not->toContain($word)
            // No key shown raw: every label the screens use is translated.
            ->and((string) $html)->not->toMatch('/\b(settings\.roles|settings\.tabs|permission)\.[a-z_.]+\b/');
    }

    $lang = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
    $lang = is_array($lang) ? $lang : [];
    $keys = ['settings.tabs.roles', 'settings.roles.title', 'settings.roles.subtitle', 'settings.roles.add', 'settings.roles.edit', 'settings.roles.name',
        'settings.roles.description', 'settings.roles.people', 'settings.roles.built_in', 'settings.roles.save', 'settings.roles.saved',
        'settings.roles.delete', 'settings.roles.delete_confirm', 'settings.roles.locked_hint', 'settings.roles.money_warning_title',
        'settings.roles.money_warning_pair', 'settings.roles.money_warning_body', 'permission.fees.approve_all'];
    foreach ($keys as $key) {
        expect($lang)->toHaveKey($key);
    }
    foreach ($lang as $key => $text) {
        if (is_string($key) && is_string($text) && (str_starts_with($key, 'settings.roles.') || $key === 'settings.tabs.roles')) {
            expect($text)->not->toContain('—')->and(mb_strtolower($text))->not->toContain($word);
        }
    }
    expect($lang['settings.roles.locked_hint'])->toBe('The school admin role always keeps this, so the school can always manage its staff and roles.')
        ->and($lang['settings.roles.money_warning_title'])->toBe('This role holds both sides of a money check')
        ->and($lang['settings.roles.money_warning_pair'])->toBe(':maker, and :approver.');
});

it('has a settings.roles.group.<key> label for every module that declares a permission, and for platform', function (): void {
    $groups = ['platform'];
    foreach (app(ModuleList::class)->all as $manifest) {
        if ($manifest->permissions !== []) {
            $groups[] = $manifest->key;
        }
    }
    expect($groups)->toContain('school', 'people', 'ledger', 'fees', 'payables', 'banking');

    foreach ($groups as $group) {
        expect(Lang::has("settings.roles.group.{$group}"))->toBeTrue("settings.roles.group.{$group} is not in lang/en.json");
    }

    // Every group the form offers on any role has its label.
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    foreach (app(SchoolRoles::class)->all() as $role) {
        foreach (array_keys(app(RoleRules::class)->offered($role)) as $group) {
            expect(Lang::has("settings.roles.group.{$group}"))->toBeTrue();
        }
    }
    expect(School::query()->whereKey($a->id)->exists())->toBeTrue();
});
