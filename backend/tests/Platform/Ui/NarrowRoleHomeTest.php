<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Payables\PayablesPermission;
use App\Modules\People\Actions\SaveStaff;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Actions\SaveSchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\StaffSchools;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\ScreenPermissions;

/*
 * A member of staff whose role holds approvals and little else (the pilot's Director: payables.bill.approve_high and
 * payables.report.view; or a role ticking only the fee approvals) lands on the school's home, which opens for every
 * member of staff, with a menu that leads to their queue (pilot browser test, Blocker 1).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A staff member of $school whose only role is one of the school's own, ticking $ticks, made as the screens make it
 * (SaveSchoolRole, so every staff role's keys and the derived ones are stored too); nobody left signed in.
 *
 * @param  array<mixed>  $ticks  a data set's permission keys
 */
function nrhStaff(School $school, array $ticks, string $name): User
{
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
    $role = app(SaveSchoolRole::class)->handle(['name' => $name, 'permissions' => array_values(array_filter($ticks, is_string(...)))]);
    $email = strtolower(str_replace(' ', '.', $name)).'@example.com';
    app(SaveStaff::class)->handle(['name' => $name.' Person', 'email' => $email, 'roles' => [$role->id]]);
    ActsInSchool::none();

    return app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException('email'));
}

/** A school with Books, Payables and Fees on; nobody signed in. */
function nrhSchool(): School
{
    [$school] = Bills::books();
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));
    ActsInSchool::none();

    return $school;
}

it('gives a role holding only approvals a working home with its queue in the menu, and sends it there after sign-in', function (array $ticks, string $queue): void {
    $school = nrhSchool();
    $user = nrhStaff($school, $ticks, 'Narrow Approver');

    $held = inSchool($school, fn (): AccessContext => app(SchoolAccess::class)->resolve($user, $school));
    expect($held->can('fees.deposit.approve') || $held->can(PayablesPermission::BILL_APPROVE_HIGH))->toBeTrue()
        ->and($held->can('school.structure.view'))->toBeFalse();
    expect(app(StaffSchools::class)->landingFor($user))->toBe(route('school.home', ['school' => $school]))
        ->and(ScreenPermissions::navRoutes($school, $user))->toContain('school.home', $queue);

    http()->actingAs($user, 'web')->get("/s/{$school->slug}")->assertOk()
        ->assertSee(route($queue, ['school' => $school]), escape: false)
        ->assertSee(__('ui.nav.home'))
        ->assertDontSee(__('ui.error.403_title'));

    // The school chooser leads to the same home.
    http()->actingAs($user, 'web')->get('/schools')->assertOk()->assertSee(route('school.home', ['school' => $school]), escape: false);
})->with([
    'a director: bills above the principal\'s limit' => [[PayablesPermission::BILL_APPROVE_HIGH, 'payables.report.view'], 'payables.approvals.high'],
    'only approve_high' => [[PayablesPermission::BILL_APPROVE_HIGH], 'payables.approvals.high'],
    // The five fee approve permissions are one tick, its first speaking for the set (fees.deposit.approve among them).
    'only the fee approvals' => [['fees.concession.approve'], 'fees.approvals'],
]);

it('still refuses the home to a parent, who is no member of staff', function (): void {
    $school = nrhSchool();
    $parent = ActsInSchool::userWithRole($school, Role::Parent);

    http()->actingAs($parent, 'web')->get("/s/{$school->slug}")->assertForbidden();
    expect(ScreenPermissions::navRoutes($school, $parent))->toBe([]);
});
