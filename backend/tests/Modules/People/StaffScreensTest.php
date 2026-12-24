<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Livewire\Staff\Form as StaffForm;
use App\Modules\People\Livewire\Staff\Index as StaffIndex;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Table\TableView;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LivewireHttp;

afterEach(function (): void {
    ActsInSchool::none();
});

/** @return list<string> the staff member's roles, sorted */
function staffScreenRoles(Staff $staff): array
{
    $roles = array_values(StaffRole::query()->where('staff_id', $staff->id)->get()->map(fn (StaffRole $row): string => $row->role->value ?? 'custom')->all());
    sort($roles);

    return $roles;
}

/** The id of $school's built-in $role: the form and the role filter work in role ids. */
function staffScreenRoleId(School $school, Role $role): string
{
    return inSchool($school, fn (): string => app(SchoolRoles::class)->builtIn($role)->id);
}

it('adds a staff member with facilitator and librarian roles', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    Livewire::test(StaffForm::class)
        ->assertSee(__('role.facilitator'))
        ->set('name', 'Karma Wangchuk')
        ->set('staffNo', 'T-014')
        ->set('email', 'Karma.W@Example.com')
        ->set('phone', '17 12 34 56')
        ->set('roles', [staffScreenRoleId($a, Role::Facilitator), staffScreenRoleId($a, Role::Librarian)])
        ->call('save')
        ->assertRedirect(route('people.staff', ['school' => $a]));

    $staff = Staff::query()->where('staff_no', 'T-014')->firstOrFail();
    expect($staff->name)->toBe('Karma Wangchuk')
        ->and($staff->email)->toBe('karma.w@example.com')
        ->and($staff->phone)->toBe('+97517123456')
        ->and(staffScreenRoles($staff))->toBe(['facilitator', 'librarian']);

    // Only staff roles are offered (no parent, student or support), by id.
    $form = Livewire::test(StaffForm::class);
    $roles = $form->viewData('roleOptions');
    expect(is_array($roles) ? array_keys($roles) : [])->toBe(array_map(fn (Role $role): string => staffScreenRoleId($a, $role), Role::staff()));
});

it('sets the joining date on add and corrects it on edit, and shows a bad one under the field (browser test I1)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $facilitator = staffScreenRoleId($a, Role::Facilitator);

    Livewire::test(StaffForm::class)
        ->assertSee(__('people.staff.joined_on'))
        ->set('name', 'Pema Joiner')->set('email', 'joiner@example.com')->set('joinedOn', '2026-03-01')->set('roles', [$facilitator])
        ->call('save')
        ->assertRedirect(route('people.staff', ['school' => $a]));
    $staff = Staff::query()->where('name', 'Pema Joiner')->firstOrFail();
    expect($staff->joined_on?->toDateString())->toBe('2026-03-01');

    // The edit form opens with it, and corrects it.
    Livewire::test(StaffForm::class, ['staff' => $staff])
        ->assertSet('joinedOn', '2026-03-01')
        ->set('joinedOn', '2026-02-15')
        ->call('save')
        ->assertHasNoErrors();
    expect($staff->fresh()?->joined_on?->toDateString())->toBe('2026-02-15');

    // A date that is not one shows under the field, and nothing changes.
    $form = Livewire::test(StaffForm::class, ['staff' => $staff])->set('joinedOn', '2026-02-30')->call('save');
    $form->assertNoRedirect();
    $form->assertHasErrors(['joinedOn']);
    expect(livewireErrors($form)->first('joinedOn'))->toBe(__('people.staff.joined_on_invalid'))
        ->and($staff->fresh()?->joined_on?->toDateString())->toBe('2026-02-15');

    // Blank clears it.
    Livewire::test(StaffForm::class, ['staff' => $staff])->set('joinedOn', '')->call('save')->assertHasNoErrors();
    expect($staff->fresh()?->joined_on)->toBeNull();
});

it('asks before saving a staff member with no role, and saves once confirmed (browser test M13)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    // With no role: the question, nothing saved; Cancel goes back to the form.
    $form = Livewire::test(StaffForm::class)->set('name', 'Dawa Noroles')->call('save')
        ->assertSet('confirmingNoRole', true)->assertSee(__('people.staff.no_role_confirm', ['name' => 'Dawa Noroles']));
    $form->assertNoRedirect();
    expect(Staff::query()->where('name', 'Dawa Noroles')->exists())->toBeFalse();
    $form->call('cancelSave')->assertSet('confirmingNoRole', false);
    expect(Staff::query()->where('name', 'Dawa Noroles')->exists())->toBeFalse();

    // Confirmed: saved with no role. A confirm with no question open does nothing.
    Livewire::test(StaffForm::class)->set('name', 'Dawa Noroles')->call('confirmNoRole')->assertNoRedirect();
    expect(Staff::query()->where('name', 'Dawa Noroles')->exists())->toBeFalse();
    $form->call('save')->call('confirmNoRole')->assertRedirect(route('people.staff', ['school' => $a]));
    $staff = Staff::query()->where('name', 'Dawa Noroles')->firstOrFail();
    expect(staffScreenRoles($staff))->toBe([]);

    // With a role: no question.
    Livewire::test(StaffForm::class, ['staff' => $staff])->set('email', 'dawa@example.com')->set('roles', [staffScreenRoleId($a, Role::Librarian)])->call('save')
        ->assertSet('confirmingNoRole', false)->assertRedirect(route('people.staff', ['school' => $a]));
    expect(staffScreenRoles($staff))->toBe(['librarian']);

    // A refusal after confirming still shows under its field.
    $refused = Livewire::test(StaffForm::class)->set('name', '')->call('save')->call('confirmNoRole');
    $refused->assertNoRedirect();
    $refused->assertHasErrors(['name']);
});

it('shows the same result for a contact known elsewhere and an unknown one', function (): void {
    [$a, $b] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    // known@example.com already signs in at school B.
    $known = ActsInSchool::userWithRole($b, Role::Facilitator, 'known@example.com');
    http()->actingAs($admin, 'web');

    $add = function (string $name, string $email) use ($a): array {
        $snapshot = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/staff/create"));
        $saved = LivewireHttp::call($snapshot, 'save', [], ['name' => $name, 'email' => $email, 'roles' => [staffScreenRoleId($a, Role::Facilitator)]]);
        $saved->assertOk();
        $staff = ActsInSchool::staffOf($a, $email);
        $replace = [$staff->id => 'STAFF', $name => 'NAME', $email => 'EMAIL'];

        $edit = http()->get("/s/{$a->slug}/staff/{$staff->id}/edit");
        $editSnapshot = LivewireHttp::snapshot($edit);
        // Saving the edit form again, unchanged.
        $again = LivewireHttp::call($editSnapshot, 'save');

        return [
            'saved' => normalisedPage((string) $saved->getContent(), $replace),
            'edit' => normalisedPage((string) $edit->getContent(), $replace),
            'snapshot' => normalisedPage($editSnapshot, $replace),
            'again' => normalisedPage((string) $again->getContent(), $replace),
            'row' => normalisedPage(tableRowOf((string) http()->get("/s/{$a->slug}/staff")->getContent(), $staff->id), $replace),
        ];
    };

    $knownResult = $add('Known Person', 'known@example.com');
    $unknownResult = $add('Unknown Person', 'nobody-yet@example.com');

    // Positive control: the known contact really was bound to the new record in school A at once.
    $knownStaff = ActsInSchool::staffOf($a, 'known@example.com');
    expect(collect(bindingsIn($a))->contains(fn (array $row): bool => $row['user_id'] === $known->id && $row['subject_id'] === $knownStaff->id))->toBeTrue();
    expect($knownResult['row'])->toContain('STAFF');

    foreach (['saved', 'edit', 'snapshot', 'again', 'row'] as $part) {
        expect($knownResult[$part])->toBe($unknownResult[$part], "The {$part} differs between a known and an unknown contact.");
    }
});

it('shows the last-admin rule as a field error on roles', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'only.admin@example.com');
    ActsInSchool::signedIn($a, $admin);
    $staff = Staff::query()->where('email', 'only.admin@example.com')->firstOrFail();

    $form = Livewire::test(StaffForm::class, ['staff' => $staff])
        ->assertSet('roles', [staffScreenRoleId($a, Role::SchoolAdmin)])
        ->set('roles', [staffScreenRoleId($a, Role::Facilitator)])
        ->call('save')
        // Their own admin role: the form asks first (O19); the rule itself answers once they confirm.
        ->call('confirmSave');
    $form->assertSee(__('people.staff.last_admin'));
    $form->assertNoRedirect();
    $form->assertHasErrors(['roles']);

    expect(livewireErrors($form)->first('roles'))->toBe(__('people.staff.last_admin'))
        ->and(staffScreenRoles($staff))->toBe(['school_admin']);
});

it('archives a staff member with a reason recorded in the audit event, and their access ends on the next request', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $leaver = ActsInSchool::userWithRole($a, Role::Facilitator, 'leaver@example.com');
    $staff = ActsInSchool::staffOf($a, 'leaver@example.com');

    // Before: the leaver opens the school.
    http()->actingAs($leaver, 'web')->get("/s/{$a->slug}")->assertOk();

    ActsInSchool::signedIn($a, $admin);
    $index = Livewire::test(StaffIndex::class)
        ->call('askRowAction', 'archive', $staff->id)
        ->assertSee(__('people.staff.archive_confirm'))
        ->set('reason', '')
        ->call('confirmRowAction');
    $index->assertHasErrors(['reason']);
    expect($staff->fresh()?->archived_at)->toBeNull();

    $index->set('reason', '  Moved to another school  ')->call('confirmRowAction')->assertHasNoErrors();
    // It says so (browser test M11).
    $index->assertSee(__('ui.table.archived'));
    expect($staff->fresh()?->archived_at)->not->toBeNull()
        ->and(dbRows('select action, reason from audit_events where subject_id = ? and action = ?', [$staff->id, 'people.staff.archived']))
        ->toBe([['action' => 'people.staff.archived', 'reason' => 'Moved to another school']]);
    ActsInSchool::none();

    http()->actingAs($leaver, 'web')->get("/s/{$a->slug}")->assertForbidden();
});

it('shows the last-admin refusal above the list when the only admin is archived from it', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'sole.admin@example.com');
    $staff = ActsInSchool::staffOf($a, 'sole.admin@example.com');
    ActsInSchool::signedIn($a, $admin);

    $index = Livewire::test(StaffIndex::class)->call('runRowAction', 'archive', $staff->id, 'Leaving at the end of term');
    $index->assertSee(__('people.staff.last_admin'));

    expect(livewireErrors($index)->first('rowAction'))->toBe(__('people.staff.last_admin'))
        ->and($staff->fresh()?->archived_at)->toBeNull()
        ->and(dbStrings('select action from audit_events where subject_id = ? and action = ?', [$staff->id, 'people.staff.archived']))->toBe([]);
});

it('lets a principal view but not edit staff', function (): void {
    [$a] = twoSchools();
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::userWithRole($a, Role::Facilitator, 'colleague@example.com');
    $staff = ActsInSchool::staffOf($a, 'colleague@example.com');
    http()->actingAs($principal, 'web');

    http()->get("/s/{$a->slug}/staff")->assertOk()->assertSee('colleague@example.com')
        ->assertDontSee(__('people.staff.add'))
        ->assertDontSee("askRowAction('archive'", false)
        ->assertDontSee("/staff/{$staff->id}/edit");
    http()->get("/s/{$a->slug}/staff/create")->assertForbidden();
    http()->get("/s/{$a->slug}/staff/{$staff->id}/edit")->assertForbidden();

    ActsInSchool::signedIn($a, $principal);
    Livewire::test(StaffIndex::class)->call('runRowAction', 'archive', $staff->id, 'not allowed here')->assertForbidden();
    Livewire::test(StaffForm::class, ['staff' => $staff])->assertForbidden();
    expect($staff->fresh()?->archived_at)->toBeNull();
});

it('searches, filters by role and status, and pages the staff list', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    foreach (range(1, 30) as $n) {
        $staff = Staff::factory()->create(['name' => sprintf('Person %02d', $n)]);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $n % 3 === 0 ? Role::Librarian : Role::Facilitator]);
    }
    Staff::factory()->create(['name' => 'Gone Person', 'archived_at' => '2026-01-01 00:00:00']);

    $rows = function (Testable $component): array {
        $table = $component->viewData('table');

        return $table instanceof TableView ? array_map(fn ($row): string => $row instanceof Staff ? $row->name : '', $table->rows) : [];
    };

    $index = Livewire::test(StaffIndex::class);
    // Active staff by default; 31 with the admin, so two pages.
    $first = $rows($index);
    expect($first)->toHaveCount(25);
    expect($first)->not->toContain('Gone Person');

    $table = $index->viewData('table');
    $index->call('goToCursor', $table instanceof TableView ? $table->nextCursor : null);
    $second = $rows($index);
    // The rest, none of them seen on the first page, and still no archived staff.
    expect($second)->toHaveCount(6)
        ->and(array_intersect($first, $second))->toBe([])
        ->and($second)->not->toContain('Gone Person');
    $index->call('goToCursor', null);

    // Word by word (fix N4): "person" and "0" each match, wherever they are: 01 to 09, 10, 20 and 30.
    $index->set('search', 'person 0');
    expect($rows($index))->toHaveCount(12);
    $index->set('search', '0 person');
    expect($rows($index))->toHaveCount(12);
    $index->set('search', '')->set('filterValues', ['role' => staffScreenRoleId($a, Role::Librarian)]);
    expect($rows($index))->toHaveCount(10);
    $index->set('filterValues', ['status' => 'archived']);
    expect($rows($index))->toBe(['Gone Person']);
});

it('lists active staff for a role-only URL, and everyone for an explicit "All" status', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    foreach (['Kept Librarian' => null, 'Gone Librarian' => '2026-01-01 00:00:00'] as $name => $archivedAt) {
        $staff = Staff::factory()->create(['name' => $name, 'archived_at' => $archivedAt]);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Librarian]);
    }

    $names = function (array $filterValues): array {
        $table = Livewire::withQueryParams(['filterValues' => $filterValues])->test(StaffIndex::class)->viewData('table');

        return $table instanceof TableView ? array_map(fn ($row): string => $row instanceof Staff ? $row->name : '', $table->rows) : [];
    };

    $librarian = staffScreenRoleId($a, Role::Librarian);
    expect($names(['role' => $librarian]))->toBe(['Kept Librarian'])
        ->and($names(['role' => $librarian, 'status' => 'all']))->toBe(['Gone Librarian', 'Kept Librarian'])
        ->and($names(['role' => $librarian, 'status' => '']))->toBe(['Gone Librarian', 'Kept Librarian']);
});

it('keeps "All" statuses across a reload: the link carries a real value', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    inSchool($a, function (): void {
        Staff::factory()->create(['name' => 'Kept Person']);
        Staff::factory()->create(['name' => 'Gone Person', 'archived_at' => '2026-01-01 00:00:00']);
    });
    http()->actingAs($admin, 'web');

    // A plain load: active staff, and the status select's "All" option is the sentinel, not the empty value that
    // Livewire would drop from the URL.
    $page = http()->get("/s/{$a->slug}/staff")->assertOk()->assertSee('Kept Person')->assertDontSee('Gone Person');
    $status = Str::betweenFirst((string) $page->getContent(), 'wire:model.live="filterValues.status"', '</select>');
    expect($status)->toContain('<option value="all">')
        ->and($status)->not->toContain('<option value="">');

    // The reload (or a shared link) of the list with "All" chosen.
    http()->get("/s/{$a->slug}/staff?filterValues[status]=all")->assertOk()->assertSee('Kept Person')->assertSee('Gone Person');
});

// --- Owner decision O17: Restore --------------------------------------------------------------------------------

it('restores an archived staff member with a reason on the audit event, and they can open the school again', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $leaver = ActsInSchool::userWithRole($a, Role::Facilitator, 'back@example.com');
    $staff = ActsInSchool::staffOf($a, 'back@example.com');
    inSchool($a, fn () => app(ArchiveStaff::class)->handle($staff, 'Left the school'));

    // Archived: the school is closed to them, over real HTTP with the tenant middleware.
    http()->actingAs($leaver, 'web')->get("/s/{$a->slug}")->assertForbidden();

    ActsInSchool::signedIn($a, $admin);
    $index = Livewire::test(StaffIndex::class)->set('filterValues.status', 'archived')
        ->assertSee(__('people.staff.restore'))
        ->call('askRowAction', 'restore', $staff->id)
        ->assertSee(__('people.staff.restore_confirm'))
        // Restore asks for a reason, as Archive does.
        ->call('confirmRowAction');
    $index->assertHasErrors(['reason']);
    expect($staff->fresh()?->archived_at)->not->toBeNull();

    $index->set('reason', 'Archived by mistake')->call('confirmRowAction')->assertHasNoErrors();
    // It says so (browser test M11).
    $index->assertSee(__('ui.table.restored'));
    expect($staff->fresh()?->archived_at)->toBeNull()
        ->and(dbRows('select action, reason from audit_events where subject_id = ? order by occurred_at, id', [$staff->id]))->toBe([
            ['action' => 'people.staff.created', 'reason' => null],
            ['action' => 'people.staff.archived', 'reason' => 'Left the school'],
            ['action' => 'people.staff.restored', 'reason' => 'Archived by mistake'],
        ]);
    ActsInSchool::none();

    // Their login is bound again through the usual reconciliation: the same person opens the school.
    http()->actingAs($leaver, 'web')->get("/s/{$a->slug}")->assertOk();
});

it('offers Restore only on archived staff, refuses it on an active one and without the permission', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    [$active, $archived] = inSchool($a, fn (): array => [
        Staff::factory()->create(['name' => 'Active Person']),
        Staff::factory()->create(['name' => 'Archived Person', 'archived_at' => '2026-01-01 00:00:00']),
    ]);

    ActsInSchool::signedIn($a, $admin);
    $html = Livewire::test(StaffIndex::class)->set('filterValues.status', 'all')->html();
    expect($html)->toContain("askRowAction('restore', '{$archived->id}')")
        ->and($html)->not->toContain("askRowAction('restore', '{$active->id}')")
        // And Archive only on the active one.
        ->and($html)->toContain("askRowAction('archive', '{$active->id}')")
        ->and($html)->not->toContain("askRowAction('archive', '{$archived->id}')");

    Livewire::test(StaffIndex::class)->call('runRowAction', 'restore', $active->id, 'not archived at all')->assertForbidden();
    ActsInSchool::none();

    // A principal sees the list but is not offered Restore, and is refused on a row it applies to.
    ActsInSchool::signedIn($a, $principal);
    Livewire::test(StaffIndex::class)->set('filterValues.status', 'archived')->assertSee('Archived Person')->assertDontSee(__('people.staff.restore'));
    Livewire::test(StaffIndex::class)->call('runRowAction', 'restore', $archived->id, 'not allowed here')->assertForbidden();
    Livewire::test(StaffIndex::class)->call('askRowAction', 'restore', $archived->id)->assertForbidden();

    expect($archived->fresh()?->archived_at)->not->toBeNull()
        ->and(dbStrings('select action from audit_events where subject_id = ? and action = ?', [$archived->id, 'people.staff.restored']))->toBe([]);
});

it('warns on restore that leave left from before will lapse, only for someone archived a year or more (D30, review M10)', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    Carbon::setTestNow('2027-03-15 04:00:00');
    [$long, $short] = inSchool($a, function (): array {
        $long = Staff::factory()->create(['archived_at' => '2026-03-15 04:00:00']);
        $short = Staff::factory()->create(['archived_at' => '2026-03-15 04:00:01']);

        return [$long, $short];
    });
    ActsInSchool::signedIn($a, $admin);
    $warning = 'They were archived a year or more ago: any leave left from before will lapse, and they start with the leave of the current year only.';
    expect(__('people.staff.restore_leave_warning'))->toBe($warning);

    // Archived a year ago to the moment: warned. A second less: not.
    Livewire::test(StaffIndex::class)->set('filterValues.status', 'archived')->call('askRowAction', 'restore', $long->id)
        ->assertSee(__('people.staff.restore_confirm'))->assertSee($warning);
    Livewire::test(StaffIndex::class)->set('filterValues.status', 'archived')->call('askRowAction', 'restore', $short->id)
        ->assertSee(__('people.staff.restore_confirm'))->assertDontSee($warning);
    Carbon::setTestNow();
});

// --- Owner decision O19: your own record ------------------------------------------------------------------------

it('warns before an admin archives their own record, only then, and still archives it when another admin exists', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'me.admin@example.com');
    ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'other.admin@example.com');
    $mine = ActsInSchool::staffOf($a, 'me.admin@example.com');
    $theirs = ActsInSchool::staffOf($a, 'other.admin@example.com');
    ActsInSchool::signedIn($a, $admin);

    // Someone else's record: the usual question, no warning.
    Livewire::test(StaffIndex::class)->call('askRowAction', 'archive', $theirs->id)
        ->assertSee(__('people.staff.archive_confirm'))
        ->assertDontSee(__('people.staff.archive_own_warning'));

    // My own: the same question, and the warning.
    $index = Livewire::test(StaffIndex::class)->call('askRowAction', 'archive', $mine->id)
        ->assertSee(__('people.staff.archive_confirm'))
        ->assertSee(__('people.staff.archive_own_warning'));
    expect($mine->fresh()?->archived_at)->toBeNull();

    // Warned, then allowed: the rule is unchanged, and another admin remains. I am sent out of the school.
    $index->set('reason', 'Leaving the school')->call('confirmRowAction')->assertHasNoErrors();
    $index->assertRedirect(route('schools'));
    expect($mine->fresh()?->archived_at)->not->toBeNull()
        ->and($theirs->fresh()?->archived_at)->toBeNull();
    ActsInSchool::none();

    http()->actingAs($admin, 'web')->get("/s/{$a->slug}")->assertForbidden();
});

it('still refuses the last admin archiving their own record, warning or not', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'sole@example.com');
    $mine = ActsInSchool::staffOf($a, 'sole@example.com');
    ActsInSchool::signedIn($a, $admin);

    $index = Livewire::test(StaffIndex::class)->call('askRowAction', 'archive', $mine->id)
        ->assertSee(__('people.staff.archive_own_warning'))
        ->set('reason', 'Leaving the school')->call('confirmRowAction');
    $index->assertHasErrors(['rowAction']);
    $index->assertNoRedirect();

    expect(livewireErrors($index)->first('rowAction'))->toBe(__('people.staff.last_admin'))
        ->and($mine->fresh()?->archived_at)->toBeNull();
});

it('asks an admin to confirm before removing their own admin role, only then, and saves it when another admin exists', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'me.admin@example.com');
    ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'other.admin@example.com');
    $mine = ActsInSchool::staffOf($a, 'me.admin@example.com');
    $theirs = ActsInSchool::staffOf($a, 'other.admin@example.com');
    ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'third.admin@example.com');
    $third = ActsInSchool::staffOf($a, 'third.admin@example.com');
    [$adminRole, $principalRole, $facilitatorRole] = [staffScreenRoleId($a, Role::SchoolAdmin), staffScreenRoleId($a, Role::Principal), staffScreenRoleId($a, Role::Facilitator)];
    ActsInSchool::signedIn($a, $admin);

    // Someone else's admin role: saved at once, no question.
    Livewire::test(StaffForm::class, ['staff' => $third])->set('roles', [$facilitatorRole])->call('save')
        ->assertDontSee(__('people.staff.own_role_warning'))
        ->assertRedirect(route('people.staff', ['school' => $a]));
    expect(staffScreenRoles($third))->toBe(['facilitator']);

    // My own record, keeping the admin role: saved at once too.
    Livewire::test(StaffForm::class, ['staff' => $mine])->set('name', 'Renamed Admin')->set('roles', [$adminRole, $principalRole])->call('save')
        ->assertDontSee(__('people.staff.own_role_warning'))
        ->assertRedirect(route('people.staff', ['school' => $a]));
    expect(staffScreenRoles($mine))->toBe(['principal', 'school_admin']);

    // My own admin role unticked: the form warns and waits; nothing is saved yet.
    $form = Livewire::test(StaffForm::class, ['staff' => $mine])->set('roles', [$principalRole])->call('save')
        ->assertSee(__('people.staff.own_role_warning'))
        ->assertSee(__('people.staff.own_role_confirm'));
    $form->assertNoRedirect();
    expect(staffScreenRoles($mine))->toBe(['principal', 'school_admin']);

    // Cancelled: still nothing, and the question is gone.
    $form->call('cancelSave');
    $form->assertDontSee(__('people.staff.own_role_warning'));
    expect(staffScreenRoles($mine))->toBe(['principal', 'school_admin']);

    // Asked again and confirmed: saved (another admin remains), and I leave the staff screens I can no longer manage.
    $form->call('save');
    $form->assertSee(__('people.staff.own_role_warning'));
    $form->call('confirmSave');
    $form->assertHasNoErrors();
    $form->assertRedirect(route('schools'));
    expect(staffScreenRoles($mine))->toBe(['principal'])
        ->and(staffScreenRoles($theirs))->toBe(['school_admin']);
});

it('still refuses the last admin removing their own admin role after confirming, and guards the confirm call', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'sole@example.com');
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $mine = ActsInSchool::staffOf($a, 'sole@example.com');
    $facilitatorRole = staffScreenRoleId($a, Role::Facilitator);
    ActsInSchool::signedIn($a, $admin);

    $form = Livewire::test(StaffForm::class, ['staff' => $mine])->set('roles', [$facilitatorRole])->call('save')
        ->assertSee(__('people.staff.own_role_warning'))
        ->call('confirmSave');
    $form->assertHasErrors(['roles']);
    $form->assertNoRedirect();
    expect(livewireErrors($form)->first('roles'))->toBe(__('people.staff.last_admin'))
        ->and(staffScreenRoles($mine))->toBe(['school_admin']);

    // The confirm call is a save: it needs the permission like save() does.
    $mounted = Livewire::test(StaffForm::class, ['staff' => $mine])->set('roles', [$facilitatorRole]);
    ActsInSchool::signedIn($a, $principal);
    $mounted->call('confirmSave')->assertForbidden();
    expect(staffScreenRoles($mine))->toBe(['school_admin']);
});

// --- School roles (Task 9): the form and the list use the school's own roles ------------------------------------

/**
 * A custom role in $school named $name, granted $permissions.
 *
 * @param  list<string>  $permissions
 */
function staffScreenCustomRole(School $school, string $name, array $permissions = ['people.student.view']): SchoolRole
{
    return inSchool($school, function () use ($name, $permissions): SchoolRole {
        $role = SchoolRole::factory()->create(['name' => $name]);
        foreach ($permissions as $permission) {
            SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => $permission, 'granted' => true]);
        }

        return $role;
    });
}

/** Renames $school's built-in $role. */
function staffScreenRename(School $school, Role $role, string $name): void
{
    inSchool($school, fn () => app(SchoolRoles::class)->builtIn($role)->update(['name' => $name]));
}

/** @return list<string> the ids of the roles $staff holds, sorted */
function staffScreenRoleIds(School $school, Staff $staff): array
{
    $ids = inSchool($school, fn (): array => array_values(StaffRole::query()->where('staff_id', $staff->id)->get()->map(fn (StaffRole $row): string => $row->role_id)->all()));
    sort($ids);

    return $ids;
}

it('offers the school\'s roles, built-in and custom, on the staff form, by their current names', function (): void {
    [$a, $b] = twoSchools();
    staffScreenRename($a, Role::Facilitator, 'Class guide');
    $editor = staffScreenCustomRole($a, 'Website editor');
    $bursar = staffScreenCustomRole($a, 'Bursar');
    // Another school's role is never offered.
    staffScreenCustomRole($b, 'Other school role');
    ActsInSchool::setupAdmin($a);

    $form = Livewire::test(StaffForm::class)
        ->assertSee('Class guide')
        ->assertSee('Website editor')
        ->assertDontSee('Other school role');

    // Built-in roles in their usual order, then the school's own by name; each by id, labelled by its name now.
    expect($form->viewData('roleOptions'))->toBe([
        staffScreenRoleId($a, Role::SchoolAdmin) => __('role.school_admin'),
        staffScreenRoleId($a, Role::Principal) => __('role.principal'),
        staffScreenRoleId($a, Role::Accountant) => __('role.accountant'),
        staffScreenRoleId($a, Role::Facilitator) => 'Class guide',
        staffScreenRoleId($a, Role::Librarian) => __('role.librarian'),
        $bursar->id => 'Bursar',
        $editor->id => 'Website editor',
    ]);
});

it('saves a custom role on a staff member from the form', function (): void {
    [$a] = twoSchools();
    $editor = staffScreenCustomRole($a, 'Website editor');
    ActsInSchool::userWithRole($a, Role::Facilitator, 'karma@example.com');
    $staff = ActsInSchool::staffOf($a, 'karma@example.com');
    $facilitator = staffScreenRoleId($a, Role::Facilitator);
    ActsInSchool::setupAdmin($a);

    $form = Livewire::test(StaffForm::class, ['staff' => $staff])
        ->assertSet('roles', [$facilitator])
        ->set('roles', [$facilitator, $editor->id])
        ->call('save');
    $form->assertHasNoErrors();
    $form->assertRedirect(route('people.staff', ['school' => $a]));

    $both = [$facilitator, $editor->id];
    sort($both);
    expect(staffScreenRoleIds($a, $staff))->toBe($both);

    // Opened again, the form holds the custom role; saving another change keeps it (the form sends ids, not keys).
    $again = Livewire::test(StaffForm::class, ['staff' => $staff]);
    expect($again->get('roles'))->toEqualCanonicalizing($both);
    $again->set('name', 'Karma Choden')->call('save')->assertHasNoErrors();
    expect(staffScreenRoleIds($a, $staff))->toBe($both)
        ->and($staff->fresh()?->name)->toBe('Karma Choden');

    // A custom role alone is enough.
    Livewire::test(StaffForm::class, ['staff' => $staff])->set('roles', [$editor->id])->call('save')->assertHasNoErrors();
    expect(staffScreenRoleIds($a, $staff))->toBe([$editor->id]);
});

it('shows renamed and custom role names in the staff list and filters by a custom role', function (): void {
    [$a] = twoSchools();
    staffScreenRename($a, Role::Librarian, 'Library keeper');
    $editor = staffScreenCustomRole($a, 'Website editor');
    ActsInSchool::setupAdmin($a);
    $both = Staff::factory()->create(['name' => 'Both Roles']);
    // Given custom first: the list still shows the built-in role first, in the form's order.
    StaffRole::factory()->forRole($editor)->create(['staff_id' => $both->id]);
    StaffRole::factory()->create(['staff_id' => $both->id, 'role' => Role::Facilitator]);
    $keeper = Staff::factory()->create(['name' => 'Keeper Only']);
    StaffRole::factory()->create(['staff_id' => $keeper->id, 'role' => Role::Librarian]);

    $names = function (Testable $component): array {
        $table = $component->viewData('table');

        return $table instanceof TableView ? array_map(fn ($row): string => $row instanceof Staff ? $row->name : '', $table->rows) : [];
    };

    $index = Livewire::test(StaffIndex::class)
        ->assertSee(__('role.facilitator').', Website editor')
        ->assertSee('Library keeper')
        ->assertDontSee(__('role.librarian'));

    // The filter offers the school's roles by name, and narrows the list to holders of the custom role.
    $table = $index->viewData('table');
    $filter = $table instanceof TableView ? collect($table->filters)->firstWhere('key', 'role') : null;
    expect($filter?->labels())->toBe(inSchool($a, fn (): array => app(SchoolRoles::class)->all()->pluck('name', 'id')->all()))
        ->and($filter?->labels()[$editor->id] ?? null)->toBe('Website editor');

    $index->set('filterValues', ['role' => $editor->id]);
    expect($names($index))->toBe(['Both Roles']);
    $index->set('filterValues', ['role' => staffScreenRoleId($a, Role::Librarian)]);
    expect($names($index))->toBe(['Keeper Only']);
    // A built-in key is no longer a value of the filter: ignored, everyone listed.
    $index->set('filterValues', ['role' => 'librarian']);
    expect($names($index))->toContain('Both Roles', 'Keeper Only');
});

it('still asks before the signed-in admin takes the school admin role off themselves', function (): void {
    [$a] = twoSchools();
    $editor = staffScreenCustomRole($a, 'Website editor');
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'me.admin@example.com');
    ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'other.admin@example.com');
    $mine = ActsInSchool::staffOf($a, 'me.admin@example.com');
    $adminRole = staffScreenRoleId($a, Role::SchoolAdmin);
    ActsInSchool::signedIn($a, $admin);

    // Keeping the admin role and adding a custom one: saved at once.
    Livewire::test(StaffForm::class, ['staff' => $mine])->set('roles', [$adminRole, $editor->id])->call('save')
        ->assertDontSee(__('people.staff.own_role_warning'))
        ->assertRedirect(route('people.staff', ['school' => $a]));

    // Keeping only the custom role: asks first, saves nothing yet.
    $form = Livewire::test(StaffForm::class, ['staff' => $mine])->set('roles', [$editor->id])->call('save')
        ->assertSee(__('people.staff.own_role_warning'));
    $form->assertNoRedirect();
    $kept = [$adminRole, $editor->id];
    sort($kept);
    expect(staffScreenRoleIds($a, $mine))->toBe($kept);

    $form->call('confirmSave');
    $form->assertHasNoErrors();
    $form->assertRedirect(route('schools'));
    expect(staffScreenRoleIds($a, $mine))->toBe([$editor->id]);
});

it('lets a person holding only a custom role sign in and open a screen their ticks allow, and refuses the rest', function (): void {
    [$a] = twoSchools();
    $editor = staffScreenCustomRole($a, 'Website editor', ['people.student.view']);
    inSchool($a, fn () => StaffRole::factory()->forRole($editor)->create(['staff_id' => Staff::factory()->create(['email' => 'editor@example.com'])->id]));
    $user = app(IdentityBinder::class)->onVerified(identifierOf('editor@example.com'));

    // Through the real web middleware.
    http()->actingAs($user, 'web')->get("/s/{$a->slug}/students")->assertOk();
    http()->actingAs($user, 'web')->get("/s/{$a->slug}/staff")->assertForbidden();
    http()->actingAs($user, 'web')->get("/s/{$a->slug}/staff/create")->assertForbidden();
});
