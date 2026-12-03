<?php

declare(strict_types=1);

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Lang;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\LivewireHttp;

beforeEach(function (): void {
    Fixtures::enableSwitchableModules();
});

afterEach(function (): void {
    ActsInSchool::none();
});

/** SwitchModule as $user signed in to $school (as a request would run it), leaving the school afterwards. */
function switchAs(School $school, User $user, string $module, bool $on): void
{
    try {
        ActsInSchool::signedIn($school, $user);
        app(SwitchModule::class)->handle($module, $on);
    } finally {
        ActsInSchool::none();
    }
}

/** A module switched on (or off) in $school directly, as a test's starting state. */
function moduleRow(School $school, string $module, bool $on = true): SchoolModule
{
    return inSchool($school, fn (): SchoolModule => SchoolModule::factory()->create(['module_key' => $module, 'enabled_at' => $on ? now() : null]));
}

function isOn(School $school, string $module): bool
{
    return inSchool($school, fn (): bool => app(SchoolModules::class)->isOn($module));
}

function annexReady(School $school): void
{
    inSchool($school, fn () => app(SaveSetting::class)->handle('annex.ready', true));
}

it('a route of a switched-off module is not found', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);

    // Never switched on: not found, while the start route (the page that switches it on) still opens.
    http()->actingAs($admin)->get("/s/{$a->slug}/annex/things")->assertNotFound();
    http()->actingAs($accountant)->get("/s/{$a->slug}/annex/start")->assertOk();

    moduleRow($a, 'anchor');
    $row = moduleRow($a, 'annex');
    http()->actingAs($admin);
    $page = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/annex/things"));
    $page = LivewireHttp::nextSnapshot(LivewireHttp::call($page, 'sortBy', ['name'])->assertOk());

    // Switched off by the school admin: the page is not found, and neither is the open page's next update.
    switchAs($a, $admin, 'annex', false);
    expect(inSchool($a, fn () => $row->refresh()->enabled_at))->toBeNull();
    LivewireHttp::call($page, 'sortBy', ['name'])->assertNotFound();
    http()->actingAs($admin)->get("/s/{$a->slug}/annex/things")->assertNotFound();
});

it('answers for the current school only', function (): void {
    [$a, $b] = twoSchools();
    moduleRow($a, 'anchor');

    expect(isOn($a, 'anchor'))->toBeTrue()
        ->and(isOn($b, 'anchor'))->toBeFalse()
        // A module with no switch (a core module, or a feature module that declares none) is always on.
        ->and(isOn($b, 'people'))->toBeTrue()
        ->and(isOn($a, 'annex'))->toBeFalse()
        ->and(fn () => isOn($a, 'no_such_module'))->toThrow(LogicException::class);
});

it('navigation omits a switched-off module', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $routes = fn (): array => inSchool($a, fn (): array => array_map(
        fn (NavItem $item): string => $item->route,
        app(Navigation::class)->for(app(SchoolAccess::class)->resolve($admin, $a)),
    ));

    expect($routes())->not->toContain('annex.things');

    moduleRow($a, 'anchor');
    $annex = moduleRow($a, 'annex');
    expect($routes())->toContain('annex.things');

    inSchool($a, fn () => $annex->forceFill(['enabled_at' => null])->save());
    expect($routes())->not->toContain('annex.things');
});

it('refuses to switch on a module whose required module is off', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    annexReady($a);

    expect(refusedWith(fn () => switchAs($a, $admin, 'annex', true)))->toBe('module|settings.module.requires')
        ->and(isOn($a, 'annex'))->toBeFalse()
        ->and(inSchool($a, fn () => SchoolModule::query()->count()))->toBe(0);

    switchAs($a, $admin, 'anchor', true);
    switchAs($a, $admin, 'annex', true);
    expect(isOn($a, 'annex'))->toBeTrue();
});

it('refuses to switch on a module whose readiness check refuses', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    moduleRow($a, 'anchor');

    // The module's own refusal is passed on as it is.
    expect(refusedWith(fn () => switchAs($a, $admin, 'annex', true)))->toBe('module|settings.module.not_ready')
        ->and(isOn($a, 'annex'))->toBeFalse();

    annexReady($a);
    switchAs($a, $admin, 'annex', true);
    expect(isOn($a, 'annex'))->toBeTrue();
});

it('lets the school admin switch a module off, and refuses one another module still needs', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $anchor = moduleRow($a, 'anchor');
    $annex = moduleRow($a, 'annex');

    expect(refusedWith(fn () => switchAs($a, $admin, 'anchor', false)))->toBe('module|settings.module.required_by')
        ->and(isOn($a, 'anchor'))->toBeTrue();

    switchAs($a, $admin, 'annex', false);
    switchAs($a, $admin, 'anchor', false);

    // Switched off keeps the row, with enabled_at null: that is what R2 tells apart from never switched on.
    expect(isOn($a, 'annex'))->toBeFalse()
        ->and(isOn($a, 'anchor'))->toBeFalse()
        ->and(inSchool($a, fn () => SchoolModule::query()->whereNull('enabled_at')->count()))->toBe(2);

    $events = inSchool($a, fn (): array => auditTrail($anchor->id));
    expect(array_map(fn (AuditEvent $event): string => $event->action, $events))->toBe(['platform.school_module.created', 'platform.school_module.updated'])
        ->and($events[1]->after)->toBe(['enabled_at' => null])
        ->and($events[1]->actor_user_id)->toBe($admin->id);

    // Switching off what is already off, or never on, changes nothing.
    switchAs($a, $admin, 'anchor', false);
    expect(inSchool($a, fn (): array => auditTrail($anchor->id)))->toHaveCount(2);
    expect(inSchool($a, fn (): array => auditTrail($annex->id)))->toHaveCount(2);
});

it('refuses an unknown module, one without a switch, and anyone without access', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);

    expect(refusedWith(fn () => switchAs($a, $admin, 'people', false)))->toBe('module|settings.module.not_switchable')
        ->and(refusedWith(fn () => switchAs($a, $admin, 'no_such_module', true)))->toBe('module|settings.module.not_switchable')
        ->and(fn () => switchAs($a, $principal, 'anchor', true))->toThrow(AuthorizationException::class)
        // A job or the console has no signed-in access.
        ->and(fn () => inSchool($a, fn () => app(SwitchModule::class)->handle('anchor', true)))->toThrow(AuthorizationException::class)
        ->and(isOn($a, 'anchor'))->toBeFalse();
});

it('lets the module\'s setup permission switch it on but not off', function (): void {
    [$a] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);

    switchAs($a, $accountant, 'anchor', true);
    expect(isOn($a, 'anchor'))->toBeTrue();

    expect(fn () => switchAs($a, $accountant, 'anchor', false))->toThrow(AuthorizationException::class)
        ->and(isOn($a, 'anchor'))->toBeTrue();

    // The setup permission still meets the module's own rules (requires, readiness).
    expect(refusedWith(fn () => switchAs($a, $accountant, 'annex', true)))->toBe('module|settings.module.not_ready');
    annexReady($a);
    switchAs($a, $accountant, 'annex', true);
    expect(isOn($a, 'annex'))->toBeTrue();
});

it('refuses the setup permission switching back on a module the school admin switched off', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);

    switchAs($a, $accountant, 'anchor', true);
    switchAs($a, $admin, 'anchor', false);

    expect(fn () => switchAs($a, $accountant, 'anchor', true))->toThrow(AuthorizationException::class)
        ->and(isOn($a, 'anchor'))->toBeFalse();

    switchAs($a, $admin, 'anchor', true);
    expect(isOn($a, 'anchor'))->toBeTrue();
});

it('switches a module on at the end of its setup only if it was never switched', function (): void {
    [$a, $b, $c] = [...twoSchools(), School::factory()->create()];
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $atSetup = function (School $school, User $user, string $module): bool {
        try {
            ActsInSchool::signedIn($school, $user);

            return app(SwitchModule::class)->switchOnAtSetup($module);
        } finally {
            ActsInSchool::none();
        }
    };

    // Never switched: switched on, as its setup permission may the first time.
    expect($atSetup($a, $accountant, 'anchor'))->toBeTrue()
        ->and(isOn($a, 'anchor'))->toBeTrue()
        // Already on: nothing to do.
        ->and($atSetup($a, $accountant, 'anchor'))->toBeFalse();

    // Switched off by the school admin (a row with enabled_at null): left off, and no refusal, for the setup has
    // done its work; only settings.modules.manage switches it back on.
    $offAccountant = ActsInSchool::userWithRole($b, Role::Accountant);
    moduleRow($b, 'anchor', on: false);
    expect($atSetup($b, $offAccountant, 'anchor'))->toBeFalse()
        ->and(isOn($b, 'anchor'))->toBeFalse();

    // Still the module's own rules, and still a permission: neither setup nor modules permission is refused.
    $cAccountant = ActsInSchool::userWithRole($c, Role::Accountant);
    expect(refusedWith(fn () => $atSetup($c, $cAccountant, 'annex')))->toBe('module|settings.module.requires')
        ->and(fn () => $atSetup($a, $principal, 'annex'))->toThrow(AuthorizationException::class)
        ->and(isOn($a, 'annex'))->toBeFalse();
});

it('forgets a module\'s switch at a reset of its setup, so its setup switches it on again, unless a module that needs it is on', function (): void {
    [$a, $b] = twoSchools();
    $accountant = ActsInSchool::userWithRole($a, Role::Accountant);
    moduleRow($a, 'anchor');

    // The console has no permission to check: the reset (ledger:reset-books) is the platform owner's.
    inSchool($a, fn () => app(SwitchModule::class)->forgetAtReset('anchor'));
    expect(inSchool($a, fn (): int => SchoolModule::query()->count()))->toBe(0)
        ->and(isOn($a, 'anchor'))->toBeFalse()
        ->and(inSchool($a, fn (): bool => AuditEvent::query()->where('action', 'like', '%.deleted')->exists()))->toBeTrue();

    // Never switched again, so its setup permission switches it on the first time, as before.
    try {
        ActsInSchool::signedIn($a, $accountant);
        expect(app(SwitchModule::class)->switchOnAtSetup('anchor'))->toBeTrue();
    } finally {
        ActsInSchool::none();
    }

    // A module that needs it, switched on (or kept, switched off), keeps it: the reset is refused.
    moduleRow($b, 'anchor');
    moduleRow($b, 'annex');
    expect(refusedWith(fn () => inSchool($b, fn () => app(SwitchModule::class)->forgetAtReset('anchor'))))->toBe('module|settings.module.required_by')
        ->and(isOn($b, 'anchor'))->toBeTrue();

    // None to forget: nothing happens; an unknown module is refused as with handle().
    inSchool($a, fn () => app(SwitchModule::class)->forgetAtReset('annex'));
    expect(refusedWith(fn () => inSchool($a, fn () => app(SwitchModule::class)->forgetAtReset('nothing'))))->toBe('module|settings.module.not_switchable');
});

it('names every switchable module of the app on the school admin\'s switch (phase C review M14)', function (): void {
    $switchable = (new ModuleList(ModuleRegistry::all()))->switchable();
    expect($switchable)->not->toBe([]);

    foreach ($switchable as $manifest) {
        expect(Lang::has("modules.{$manifest->key}.name"))->toBeTrue("modules.{$manifest->key}.name is not in lang/en.json");
    }
});
