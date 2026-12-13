<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use App\Platform\Identity\LocalSignIn;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Tenancy\Models\School;
use Carbon\Carbon;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\TestDatabaseName;

/*
 * The local-only sign-in link (owner's ruling 2026-12-09): `php artisan dev:sign-in-link` prints a signed, single-use
 * link that signs an existing user in for a browser test, without a login code. It exists only in the local
 * environment: the command refuses elsewhere and the route is not registered.
 */

beforeEach(function (): void {
    Queue::fake();
});

/** As the local app runs: the local environment, with the local-only routes loaded as routes/web.php loads them there. */
function asLocalApp(): void
{
    app()->instance('env', 'local');
    Route::middleware('web')->group(LocalSignIn::ROUTES);
    app('router')->getRoutes()->refreshNameLookups();
}

/** A staff record (with $role) carrying $email in $school, never signed in (no user yet, as in the demo seed). */
function localStaff(School $school, string $email, Role $role = Role::SchoolAdmin): Staff
{
    return inSchool($school, function () use ($email, $role): Staff {
        $staff = Staff::factory()->create(['email' => $email]);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);

        return $staff;
    });
}

/** The command's link for $email; fails the test unless it gave one. */
function localLink(string $email, ?string $school = null): string
{
    $exit = Artisan::call('dev:sign-in-link', ['email' => $email] + ($school === null ? [] : ['--school' => $school]));
    $url = trim(Artisan::output());

    expect($exit)->toBe(0, $url)->and($url)->toContain('/dev/sign-in?');

    return $url;
}

/** Runs the command and returns its exit code and output, for the refusals. */
function localLinkRefused(string $email, ?string $school = null): string
{
    $exit = Artisan::call('dev:sign-in-link', ['email' => $email] + ($school === null ? [] : ['--school' => $school]));
    $output = Artisan::output();

    expect($exit)->not->toBe(0)->and($output)->not->toContain('/dev/sign-in');

    return $output;
}

/** route:list in a fresh process under $env, on the test database (read only). */
function routeListIn(string $env): ProcessResult
{
    return Process::path(base_path())
        ->env(['APP_ENV' => $env, 'DB_DATABASE' => TestDatabaseName::resolve()])
        ->run([PHP_BINARY, 'artisan', 'route:list', '--json']);
}

it('signs a staff member in through the link, binding them as a sign-in does, and lands on the staff home', function (): void {
    [$a] = twoSchools();
    localStaff($a, 'local@example.com');
    asLocalApp();

    $url = localLink('Local@Example.com');
    expect(Auth::guard('web')->check())->toBeFalse();

    http()->get($url)->assertRedirect(route('school.home', ['school' => $a]));

    $user = Auth::guard('web')->user();
    expect($user)->toBeInstanceOf(User::class)
        ->and(UserIdentifier::query()->where('value', 'local@example.com')->whereNotNull('verified_at')->value('user_id'))->toBe($user?->id)
        ->and(bindingsIn($a))->toHaveCount(1);
    http()->get("/s/{$a->slug}")->assertOk();
    // No sign-in notice is queued: a local sign-in sends nothing.
    Queue::assertNothingPushed();
});

it('lands in the --school given (slug or id), the chooser without it, and /owner for a platform owner', function (): void {
    [$a, $b] = twoSchools();
    localStaff($a, 'two@example.com');
    localStaff($b, 'two@example.com', Role::Accountant);
    platformOwner('boss@example.com');
    asLocalApp();

    http()->get(localLink('two@example.com', $b->slug))->assertRedirect(route('school.home', ['school' => $b]));
    Auth::guard('web')->logout();
    http()->get(localLink('two@example.com', $a->id))->assertRedirect(route('school.home', ['school' => $a]));
    Auth::guard('web')->logout();
    http()->get(localLink('two@example.com'))->assertRedirect(route('schools'));
    Auth::guard('web')->logout();
    http()->get(localLink('boss@example.com'))->assertRedirect(url('/owner'));
});

it('refuses a reused, tampered or expired link without signing anyone in', function (): void {
    [$a] = twoSchools();
    localStaff($a, 'once@example.com');
    localStaff($a, 'other@example.com');
    asLocalApp();

    $url = localLink('once@example.com');
    http()->get($url)->assertRedirect();
    Auth::guard('web')->logout();
    // Used once: refused the second time.
    http()->get($url)->assertForbidden();
    expect(Auth::guard('web')->check())->toBeFalse();

    // Another user's email put into a good link breaks its signature.
    $tampered = str_replace('once%40example.com', 'other%40example.com', localLink('once@example.com'));
    expect($tampered)->toContain('other%40example.com');
    http()->get($tampered)->assertForbidden();
    expect(Auth::guard('web')->check())->toBeFalse();

    // Fifteen minutes and it is gone.
    $late = localLink('once@example.com');
    Carbon::setTestNow(now()->addMinutes(LocalSignIn::MINUTES + 1));
    http()->get($late)->assertForbidden();
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('refuses an unknown email, an archived staff member, an inactive school and a school the user is not staff of', function (): void {
    [$a, $b] = twoSchools();
    $gone = localStaff($a, 'gone@example.com');
    inSchool($a, fn () => $gone->forceFill(['archived_at' => now()])->save());
    $closed = School::factory()->create(['is_active' => false]);
    localStaff($closed, 'closed@example.com');
    localStaff($a, 'here@example.com');
    asLocalApp();

    $unknown = localLinkRefused('nobody@example.com');
    // One answer for every refusal, as the sign-in page gives: it says nothing about why.
    expect(localLinkRefused('gone@example.com'))->toBe($unknown)
        ->and(localLinkRefused('closed@example.com'))->toBe($unknown)
        ->and(localLinkRefused('here@example.com', $b->slug))->toBe($unknown)
        ->and(localLinkRefused('here@example.com', 'no-such-school'))->toBe($unknown)
        ->and(localLinkRefused('not an email'))->toBe($unknown);
});

it('checks again when the link is opened: a staff member archived since is not signed in', function (): void {
    [$a] = twoSchools();
    $staff = localStaff($a, 'later@example.com');
    asLocalApp();
    $url = localLink('later@example.com', $a->slug);

    inSchool($a, fn () => $staff->forceFill(['archived_at' => now()])->save());

    http()->get($url)->assertForbidden();
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('refuses to run outside the local environment', function (string $env): void {
    [$a] = twoSchools();
    localStaff($a, 'prod@example.com');
    app()->instance('env', $env);

    $exit = Artisan::call('dev:sign-in-link', ['email' => 'prod@example.com']);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain(__('identity.local_sign_in.local_only'))
        ->and(str_contains($output, '/dev/sign-in'))->toBeFalse();
})->with(['production', 'testing', 'staging']);

it('has no route outside the local environment, and the link\'s page answers 404 there even if routed', function (): void {
    // This test process is the testing environment: the route was never registered.
    expect(Route::has(LocalSignIn::ROUTE))->toBeFalse();
    http()->get('/dev/sign-in')->assertNotFound();

    // Booted afresh under each environment: only local registers it.
    foreach (['production' => false, 'staging' => false, 'testing' => false, 'local' => true] as $env => $registered) {
        $list = routeListIn($env);
        expect($list->exitCode())->toBe(0, $list->errorOutput())
            ->and(str_contains($list->output(), '"name":"'.LocalSignIn::ROUTE.'"'))->toBe($registered, $env);
    }

    // A link made in local, opened once the app is no longer local: 404, nobody signed in.
    [$a] = twoSchools();
    localStaff($a, 'moved@example.com');
    asLocalApp();
    $url = localLink('moved@example.com');
    app()->instance('env', 'production');
    http()->get($url)->assertNotFound();
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('is a signed GET with no school parameter, so the tenant route guard rails do not apply to it', function (): void {
    asLocalApp();
    $route = Route::getRoutes()->getByName(LocalSignIn::ROUTE);

    expect($route)->not->toBeNull()
        ->and($route?->methods())->toBe(['GET', 'HEAD'])
        ->and($route?->gatherMiddleware())->toContain('web', 'signed')
        ->and($route?->parameterNames())->toBe([]);
});
