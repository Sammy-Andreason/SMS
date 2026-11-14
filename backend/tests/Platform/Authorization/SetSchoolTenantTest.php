<?php

declare(strict_types=1);

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Http\SetSchoolTenant;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();

    Route::middleware(['web', 'auth', 'school.web'])->prefix('s/{school:slug}/probe')->group(function (): void {
        Route::get('state', fn (): array => [
            'school' => app(CurrentSchool::class)->id(),
            'setting' => dbSchoolSetting(),
            'user' => Context::get('user_id'),
            'access' => app()->bound(AccessContext::class),
        ])->middleware('can:fixture.things.view');
        Route::get('things/{thing}', fn (School $school, FixtureParent $thing): string => $thing->name)->middleware('can:fixture.things.view');
        // A permission the parent role holds: only the tenant middleware stands between a parent and this route.
        Route::get('children', fn (): string => 'children')->middleware('can:app.children.view');
    });
});

it('runs after authentication and before route model binding and the route permission', function (): void {
    $route = Route::getRoutes()->match(request()->create('/s/any/probe/things/x'));
    $order = [];
    foreach (app('router')->gatherRouteMiddleware($route) as $middleware) {
        $order[] = is_string($middleware) ? explode(':', $middleware)[0] : 'closure';
    }
    $position = fn (string $class): int => (int) array_search($class, $order, true);

    expect($order)->toContain(Authenticate::class, SetSchoolTenant::class, SubstituteBindings::class, Authorize::class);

    expect($position(Authenticate::class))->toBeLessThan($position(SetSchoolTenant::class))
        ->and($position(SetSchoolTenant::class))->toBeLessThan($position(SubstituteBindings::class))
        ->and($position(SubstituteBindings::class))->toBeLessThan($position(Authorize::class));
});

it('is Livewire persistent middleware, together with the route permission check', function (): void {
    expect(Livewire::getPersistentMiddleware())->toContain(SetSchoolTenant::class, Authorize::class, Authenticate::class);
});

it('binds model parameters inside the school, so another school\'s id is 404', function (): void {
    [$a, $b] = twoSchools();
    http()->actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    $ours = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'ours']));
    $theirs = inSchool($b, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'theirs']));

    http()->get("/s/{$a->slug}/probe/things/{$ours->id}")->assertOk()->assertSee('ours');
    http()->get("/s/{$a->slug}/probe/things/{$theirs->id}")->assertNotFound();
});

it('puts the school, the access and the user id in place for the request and clears them all afterwards', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    http()->actingAs($user);

    http()->get("/s/{$a->slug}/probe/state")->assertOk()->assertExactJson([
        'school' => $a->id, 'setting' => $a->id, 'user' => $user->id, 'access' => true,
    ]);

    expect(app(CurrentSchool::class)->id())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(Context::has('user_id'))->toBeFalse()
        ->and(app()->bound(AccessContext::class))->toBeFalse();
});

it('answers 403 and leaves nothing set for a user with no role in the school', function (): void {
    [$a, $b] = twoSchools();
    http()->actingAs(ActsInSchool::userWithRole($b, Role::SchoolAdmin));

    http()->get("/s/{$a->slug}/probe/state")->assertForbidden();

    expect(app(CurrentSchool::class)->id())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(Context::has('user_id'))->toBeFalse()
        ->and(app()->bound(AccessContext::class))->toBeFalse();
});

it('answers 403 and leaves nothing set for a parent or a student, even on a route whose permission they hold', function (Role $role): void {
    [$a] = twoSchools();
    http()->actingAs(ActsInSchool::userWithRole($a, $role));

    http()->get("/s/{$a->slug}/probe/children")->assertForbidden();
    http()->get("/s/{$a->slug}/probe/state")->assertForbidden();

    expect(app(CurrentSchool::class)->id())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(Context::has('user_id'))->toBeFalse()
        ->and(app()->bound(AccessContext::class))->toBeFalse();
})->with([Role::Parent, Role::Student]);

it('lets a staff member who is also a parent in', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Facilitator, 'both-roles@example.com');
    ActsInSchool::userWithRole($a, Role::Parent, 'both-roles@example.com');
    http()->actingAs($user);

    http()->get("/s/{$a->slug}/probe/children")->assertOk();
});

it('sends a guest to the sign-in page', function (): void {
    [$a] = twoSchools();

    http()->get("/s/{$a->slug}/probe/state")->assertRedirect('/login');
});
