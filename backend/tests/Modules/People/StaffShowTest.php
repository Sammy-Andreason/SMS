<?php

declare(strict_types=1);

use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Livewire\Staff\Form as StaffForm;
use App\Modules\People\Livewire\Staff\Index as StaffIndex;
use App\Modules\People\Livewire\Staff\Show as StaffShow;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

/**
 * The staff page (`/staff/{staff}`, P2): details and qualifications for whoever may view staff, the CID masked but
 * to people.staff.private holders (T5); the form's new fields; the list's name linking here.
 */
afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * @param  array<string, mixed>  $data
 */
function profiledStaff(School $school, array $data = []): Staff
{
    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle([
        'name' => 'Karma Wangchuk', 'staff_no' => 'T-014', 'email' => 'karma@example.com', 'roles' => ['facilitator'],
        'cid' => '11501001234', 'employment_type' => 'contract', 'joined_on' => '2025-02-01',
        'qualifications' => 'B.Ed, Paro College of Education', ...$data,
    ]));
}

function staffPage(School $school, Staff $staff): string
{
    return "/s/{$school->slug}/staff/{$staff->id}";
}

it('shows the profile with the CID masked to the principal and in full to the school admin', function (): void {
    [$a] = twoSchools();
    $staff = profiledStaff($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    // The principal: the last four only, and the full number nowhere in the page or its component state.
    $page = http()->actingAs($principal, 'web')->get(staffPage($a, $staff))->assertOk();
    $page->assertSee('Karma Wangchuk')
        ->assertSee('T-014')
        ->assertSee('karma@example.com')
        ->assertSee(__('role.facilitator'))
        ->assertSee(__('people.staff.employment_type.contract'))
        ->assertSee('B.Ed, Paro College of Education')
        ->assertSee('•••••••1234')
        ->assertDontSee('11501001234')
        ->assertDontSee('1150100')
        // No Edit for a viewer.
        ->assertDontSee("/s/{$a->slug}/staff/{$staff->id}/edit");

    // The school admin: the CID in full, and Edit.
    http()->actingAs($admin, 'web')->get(staffPage($a, $staff))->assertOk()
        ->assertSee('11501001234')
        ->assertSee("/s/{$a->slug}/staff/{$staff->id}/edit");

    // No CID, no CID row.
    $none = profiledStaff($a, ['name' => 'Pema', 'staff_no' => 'T-015', 'email' => 'pema@example.com', 'cid' => '']);
    http()->actingAs($principal, 'web')->get(staffPage($a, $none))->assertOk()->assertDontSee('•••••••');

    // A CID of four characters or fewer shows the mask alone (ruling T63).
    $short = profiledStaff($a, ['name' => 'Dorji', 'staff_no' => 'T-016', 'email' => 'dorji@example.com', 'cid' => 'A12']);
    http()->actingAs($principal, 'web')->get(staffPage($a, $short))->assertOk()
        ->assertSee('•••••••')
        ->assertDontSee('•••••••A12');

    // Another school's staff member is not found.
    $b = School::factory()->create();
    $elsewhere = profiledStaff($b, ['email' => 'elsewhere@example.com']);
    http()->actingAs($admin, 'web')->get(staffPage($a, $elsewhere))->assertNotFound();
});

it('shows "in 12 days" beside a contract end 12 days away', function (): void {
    [$a] = twoSchools();
    // 1 March in Thimphu (UTC+6) is still 28 February in UTC until 18:00: the school's date counts.
    Carbon::setTestNow('2027-02-28 20:00:00');
    $staff = profiledStaff($a, ['contract_ends_on' => '2027-03-13', 'probation_ends_on' => '2027-05-01']);
    ActsInSchool::setupAdmin($a);

    Livewire::test(StaffShow::class, ['staff' => $staff])
        // Dates read as everywhere else (browser test M10).
        ->assertSee('13 Mar 2027 (in 12 days)')
        ->assertDontSee('2027-03-13')
        ->assertSee('1 May 2027')
        // 61 days away: no count.
        ->assertDontSee(trans_choice('people.staff.ends_in', 61, ['days' => 61]));

    expect(trans_choice('people.staff.ends_in', 12, ['days' => 12]))->toBe('in 12 days');

    // Today, tomorrow and 30 days count; a day past does not.
    foreach (['2027-03-01' => 'today', '2027-03-02' => 'in 1 day', '2027-03-31' => 'in 30 days'] as $date => $shown) {
        $staff = inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['contract_ends_on' => $date], $staff));
        Livewire::test(StaffShow::class, ['staff' => $staff])->assertSee($shown);
    }

    $staff = inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['contract_ends_on' => '2027-02-28', 'probation_ends_on' => ''], $staff));
    $html = Livewire::test(StaffShow::class, ['staff' => $staff])->assertSee('28 Feb 2027')->html();
    expect(str_contains($html, 'today') || preg_match('/in \d+ days?/', $html) === 1)->toBeFalse();
});

it('refuses the staff page to a facilitator', function (): void {
    [$a] = twoSchools();
    $staff = profiledStaff($a);
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);

    http()->actingAs($facilitator, 'web')->get(staffPage($a, $staff))->assertForbidden();

    ActsInSchool::signedIn($a, $facilitator);
    Livewire::test(StaffShow::class, ['staff' => $staff])->assertForbidden();
});

it('links each name on the staff list to the staff page, for a viewer too', function (): void {
    [$a] = twoSchools();
    $staff = profiledStaff($a);
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));

    Livewire::test(StaffIndex::class)->assertSeeHtml('href="'.route('people.staff.show', ['school' => $a, 'staff' => $staff]).'"');
});

it('edits the profile on the form, the CID only for people.staff.private holders', function (): void {
    [$a] = twoSchools();
    $staff = profiledStaff($a);

    // The school admin sees and changes the CID, and the profile fields.
    ActsInSchool::setupAdmin($a);
    Livewire::test(StaffForm::class, ['staff' => $staff])
        ->assertSet('cid', '11501001234')
        ->assertSet('employmentType', 'contract')
        ->set('cid', '11509998887')
        ->set('employmentType', 'permanent')
        ->set('contractEndsOn', '')
        ->set('probationEndsOn', '2027-04-30')
        ->set('qualifications', 'M.Ed')
        ->call('save')
        ->assertHasNoErrors();

    $stored = inSchool($a, fn (): Staff => Staff::query()->findOrFail($staff->id));
    expect($stored->cid)->toBe('11509998887')
        ->and($stored->employment_type?->value)->toBe('permanent')
        ->and($stored->contract_ends_on)->toBeNull()
        ->and($stored->probation_ends_on?->toDateString())->toBe('2027-04-30')
        ->and($stored->qualifications)->toBe('M.Ed');

    // A manager without people.staff.private: no CID in the form's state or page, and a save keeps it.
    ActsInSchool::none();
    $manager = ActsInSchool::userWithRole($a, Role::Principal);
    inSchool($a, function (): void {
        $principalRole = app(SchoolRoles::class)->builtIn(Role::Principal);
        SchoolRolePermission::factory()->create(['role_id' => $principalRole->id, 'permission' => 'people.staff.manage']);
    });
    ActsInSchool::signedIn($a, $manager);

    Livewire::test(StaffForm::class, ['staff' => $staff])
        ->assertSet('cid', '')
        ->assertDontSee('11509998887')
        ->assertDontSee(__('people.staff.cid'))
        ->set('qualifications', 'M.Ed, B.Ed')
        ->call('save')
        ->assertHasNoErrors();
    // The page as sent, component state included: the admin's carries the CID, the manager's does not.
    ActsInSchool::none();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    http()->actingAs($admin, 'web')->get("/s/{$a->slug}/staff/{$staff->id}/edit")->assertOk()->assertSee('11509998887');
    http()->actingAs($manager, 'web')->get("/s/{$a->slug}/staff/{$staff->id}/edit")->assertOk()->assertDontSee('11509998887');
    ActsInSchool::signedIn($a, $manager);

    $stored = inSchool($a, fn (): Staff => Staff::query()->findOrFail($staff->id));
    expect($stored->cid)->toBe('11509998887')
        ->and($stored->qualifications)->toBe('M.Ed, B.Ed');

    // Setting the property by hand changes nothing: the form never sends it for them.
    Livewire::test(StaffForm::class, ['staff' => $staff])->set('cid', '11505556667')->call('save');
    expect(inSchool($a, fn (): ?string => Staff::query()->findOrFail($staff->id)->cid))->toBe('11509998887');
});

it('shows each detail, with "Nothing recorded" where there is none, and dates as everywhere else (browser test M10, M13)', function (): void {
    [$a] = twoSchools();
    $bare = inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Bare Person', 'roles' => []]));
    $full = profiledStaff($a);
    ActsInSchool::setupAdmin($a);

    // Livewire's block markers taken out, so each label is followed straight by its value.
    $html = (string) preg_replace('/<!--.*?-->/s', '', Livewire::test(StaffShow::class, ['staff' => $bare])->html());
    foreach (['people.staff.staff_no', 'people.staff.cid', 'people.staff.email', 'people.staff.phone', 'people.staff.roles', 'people.staff.employment_type_label', 'people.staff.joined_on', 'people.staff.contract_ends_on', 'people.staff.probation_ends_on'] as $label) {
        expect($html)->toMatch('/'.preg_quote((string) __($label), '/').'<\/dt>\s*<dd class="m-0 text-muted">'.preg_quote((string) __('people.staff.nothing_recorded'), '/').'/');
    }

    Livewire::test(StaffShow::class, ['staff' => $full])->assertSeeInOrder([__('people.staff.joined_on'), '1 Feb 2025'])->assertDontSee('2025-02-01');
});
