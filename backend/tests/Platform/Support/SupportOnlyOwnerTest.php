<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Owner\Actions\CreateSchool;
use App\Platform\Support\Actions\RevokeSupport;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Auth;
use Tests\Support\ActsInSchool;
use Tests\Support\LivewireHttp;

/**
 * Fix C1: a platform owner's account is support-only. It takes no role from a binding in any school (a staff record,
 * a guardian or a student carrying its contact), only Support, and only while the school has an active grant. So
 * the owner can never keep access after a grant ends, and every request it makes in a school is audited as support.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

it('gives an owner who makes themself school admin under a grant nothing beyond support, during or after it', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner('owner-self@example.com');
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $grant = grantSupport($a);

    // As support, the owner adds a staff record carrying their own verified email, as a school admin.
    http()->actingAs($owner);
    $form = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/staff/create"));
    LivewireHttp::call($form, 'save', [], ['name' => 'Self Made', 'email' => 'owner-self@example.com', 'roles' => ['school_admin']])->assertOk();
    expect(inSchool($a, fn (): bool => Staff::query()->where('email', 'owner-self@example.com')->exists()))->toBeTrue();

    // Still support only, and still audited as support.
    expect(rolesOf($owner, $a))->toBe([Role::Support]);
    $before = count(supportRequests($a));
    http()->get("/s/{$a->slug}/staff")->assertOk();
    http()->get("/s/{$a->slug}/support")->assertForbidden();
    expect(count(supportRequests($a)))->toBe($before + 2);

    // The grant ends: nothing is left.
    ActsInSchool::signedIn($a, $admin);
    app(RevokeSupport::class)->handle($grant);
    ActsInSchool::none();

    expect(rolesOf($owner, $a))->toBe([]);
    http()->actingAs($owner);
    http()->get("/s/{$a->slug}/staff")->assertForbidden();
    http()->get("/s/{$a->slug}/support")->assertForbidden();
});

it('gives the owner no access to a school they created with their own contact as its admin', function (): void {
    $owner = platformOwner('owner-own@example.com');
    Auth::guard('web')->setUser($owner);

    $school = app(CreateSchool::class)->handle('Own Contact School', 'own-contact', 'Asia/Thimphu', 'The Owner', 'owner-own@example.com', null);
    Auth::guard('web')->logout();

    expect(rolesOf($owner, $school))->toBe([]);
    http()->actingAs($owner);
    http()->get("/s/{$school->slug}")->assertForbidden();
});

it('gives an owner who is also staff somewhere only support under a grant, and audits every request', function (): void {
    [$a, $b] = twoSchools();
    $owner = platformOwner('owner-staff@example.com');
    // The owner's email is on a facilitator record in A and a school admin record in B.
    ActsInSchool::userWithRole($a, Role::Facilitator, 'owner-staff@example.com');
    ActsInSchool::userWithRole($b, Role::SchoolAdmin, 'owner-staff@example.com');

    expect(rolesOf($owner, $a))->toBe([])
        ->and(rolesOf($owner, $b))->toBe([]);
    http()->actingAs($owner);
    http()->get("/s/{$a->slug}")->assertForbidden();
    http()->get("/s/{$b->slug}")->assertForbidden();

    grantSupport($a);

    expect(rolesOf($owner, $a))->toBe([Role::Support]);
    $page = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/staff"));
    LivewireHttp::call($page, 'sortBy', ['name'])->assertOk();
    expect(count(supportRequests($a)))->toBe(2);
});

it('gives an owner who is a guardian nothing extra, with a grant or without', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner('owner-parent@example.com');
    inSchool($a, fn (): Guardian => Guardian::factory()->create(['email' => 'owner-parent@example.com']));
    ActsInSchool::userWithRole($a, Role::Student, 'owner-parent@example.com');

    expect(rolesOf($owner, $a))->toBe([]);

    grantSupport($a);
    $access = inSchool($a, fn () => app(SchoolAccess::class)->resolve($owner, $a));

    expect($access->roles)->toBe([Role::Support])
        ->and($access->guardianIds)->toBe([])
        ->and($access->studentId)->toBeNull()
        ->and($access->staffId)->toBeNull();
});
