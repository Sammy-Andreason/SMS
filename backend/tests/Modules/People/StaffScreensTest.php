<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Livewire\Staff\Form as StaffForm;
use App\Modules\People\Livewire\Staff\Index as StaffIndex;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use App\Platform\Ui\Table\TableView;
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
    $roles = array_values(StaffRole::query()->where('staff_id', $staff->id)->get()->map(fn (StaffRole $row): string => $row->role->value)->all());
    sort($roles);

    return $roles;
}

/**
 * A rendered page or a Livewire update with what differs between two people taken out: their record id, name and
 * email, and the per-request values (component ids, checksums, the CSRF token).
 *
 * @param  array<string, string>  $replace
 */
function staffScreenNormalised(string $content, array $replace): string
{
    $content = str_replace(array_keys($replace), array_values($replace), $content);

    return (string) preg_replace([
        '/wire:id=\\\\?"[^"\\\\]+\\\\?"/',
        '/(&quot;|\\\\?")checksum(&quot;|\\\\?"):(&quot;|\\\\?")[0-9a-f]+/',
        '/(&quot;|\\\\?")id(&quot;|\\\\?"):(&quot;|\\\\?")[A-Za-z0-9]+/',
        '/name="_token" value="[^"]+"/',
        '/<meta name="csrf-token" content="[^"]+"/',
        '/data-csrf="[^"]+"/',
    ], ['wire:id=X', 'checksum:X', 'id:X', '_token', 'csrf', 'data-csrf'], $content);
}

/** The table row of one staff member on the staff list page. */
function staffScreenRow(string $page, string $id): string
{
    $start = strpos($page, '<tr wire:key="row-'.$id.'"');
    $end = $start === false ? false : strpos($page, '</tr>', $start);

    return $start === false || $end === false ? '' : substr($page, $start, $end - $start);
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
        ->set('roles', ['facilitator', 'librarian'])
        ->call('save')
        ->assertRedirect(route('people.staff', ['school' => $a]));

    $staff = Staff::query()->where('staff_no', 'T-014')->firstOrFail();
    expect($staff->name)->toBe('Karma Wangchuk')
        ->and($staff->email)->toBe('karma.w@example.com')
        ->and($staff->phone)->toBe('+97517123456')
        ->and(staffScreenRoles($staff))->toBe(['facilitator', 'librarian']);

    // Only staff roles are offered (no parent, student or support).
    $form = Livewire::test(StaffForm::class);
    $roles = $form->viewData('roleOptions');
    expect(is_array($roles) ? array_keys($roles) : [])->toBe(array_map(fn (Role $role): string => $role->value, Role::staff()));
});

it('shows the same result for a contact known elsewhere and an unknown one', function (): void {
    [$a, $b] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    // known@example.com already signs in at school B.
    $known = ActsInSchool::userWithRole($b, Role::Facilitator, 'known@example.com');
    http()->actingAs($admin, 'web');

    $add = function (string $name, string $email) use ($a): array {
        $snapshot = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/staff/create"));
        $saved = LivewireHttp::call($snapshot, 'save', [], ['name' => $name, 'email' => $email, 'roles' => ['facilitator']]);
        $saved->assertOk();
        $staff = ActsInSchool::staffOf($a, $email);
        $replace = [$staff->id => 'STAFF', $name => 'NAME', $email => 'EMAIL'];

        $edit = http()->get("/s/{$a->slug}/staff/{$staff->id}/edit");
        $editSnapshot = LivewireHttp::snapshot($edit);
        // Saving the edit form again, unchanged.
        $again = LivewireHttp::call($editSnapshot, 'save');

        return [
            'saved' => staffScreenNormalised((string) $saved->getContent(), $replace),
            'edit' => staffScreenNormalised((string) $edit->getContent(), $replace),
            'snapshot' => staffScreenNormalised($editSnapshot, $replace),
            'again' => staffScreenNormalised((string) $again->getContent(), $replace),
            'row' => staffScreenNormalised(staffScreenRow((string) http()->get("/s/{$a->slug}/staff")->getContent(), $staff->id), $replace),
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
        ->assertSet('roles', ['school_admin'])
        ->set('roles', ['facilitator'])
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

    $index->set('search', 'person 0');
    expect($rows($index))->toHaveCount(9);
    $index->set('search', '')->set('filterValues', ['role' => 'librarian']);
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

    expect($names(['role' => 'librarian']))->toBe(['Kept Librarian'])
        ->and($names(['role' => 'librarian', 'status' => 'all']))->toBe(['Gone Librarian', 'Kept Librarian'])
        ->and($names(['role' => 'librarian', 'status' => '']))->toBe(['Gone Librarian', 'Kept Librarian']);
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
    ActsInSchool::signedIn($a, $admin);

    // Someone else's admin role: saved at once, no question.
    Livewire::test(StaffForm::class, ['staff' => $third])->set('roles', ['facilitator'])->call('save')
        ->assertDontSee(__('people.staff.own_role_warning'))
        ->assertRedirect(route('people.staff', ['school' => $a]));
    expect(staffScreenRoles($third))->toBe(['facilitator']);

    // My own record, keeping the admin role: saved at once too.
    Livewire::test(StaffForm::class, ['staff' => $mine])->set('name', 'Renamed Admin')->set('roles', ['school_admin', 'principal'])->call('save')
        ->assertDontSee(__('people.staff.own_role_warning'))
        ->assertRedirect(route('people.staff', ['school' => $a]));
    expect(staffScreenRoles($mine))->toBe(['principal', 'school_admin']);

    // My own admin role unticked: the form warns and waits; nothing is saved yet.
    $form = Livewire::test(StaffForm::class, ['staff' => $mine])->set('roles', ['principal'])->call('save')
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
    ActsInSchool::signedIn($a, $admin);

    $form = Livewire::test(StaffForm::class, ['staff' => $mine])->set('roles', ['facilitator'])->call('save')
        ->assertSee(__('people.staff.own_role_warning'))
        ->call('confirmSave');
    $form->assertHasErrors(['roles']);
    $form->assertNoRedirect();
    expect(livewireErrors($form)->first('roles'))->toBe(__('people.staff.last_admin'))
        ->and(staffScreenRoles($mine))->toBe(['school_admin']);

    // The confirm call is a save: it needs the permission like save() does.
    $mounted = Livewire::test(StaffForm::class, ['staff' => $mine])->set('roles', ['facilitator']);
    ActsInSchool::signedIn($a, $principal);
    $mounted->call('confirmSave')->assertForbidden();
    expect(staffScreenRoles($mine))->toBe(['school_admin']);
});
