<?php

declare(strict_types=1);

use App\Modules\Website\Actions\SwitchWebsiteOn;
use App\Modules\Website\Livewire\Start;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\SchoolModules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\ArchitectureRules;
use Tests\Support\ScreenPermissions;
use Tests\Support\SourceFile;

afterEach(function (): void {
    ActsInSchool::none();
});

function websiteIsOn(): bool
{
    return app(SchoolModules::class)->isOn('website');
}

/**
 * Every reference from $files into a module other than Website, string literals included: the Website module
 * imports only App\Platform (plan, Global Constraints, "Module boundary"). Walks every other module directory under
 * app/Modules, so a module added later is covered too.
 *
 * @param  list<SourceFile>  $files
 * @return list<string>
 */
function websiteReachesOtherModules(array $files): array
{
    $problems = [];
    foreach (glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: [] as $directory) {
        $module = basename($directory);
        if ($module !== 'Website') {
            $problems = [...$problems, ...ArchitectureRules::coreImportsFeature($files, $module)];
        }
    }

    return $problems;
}

it('declares website.manage and grants it to the principal and the school admin only', function () {
    $registry = app(PermissionRegistry::class);
    foreach (Role::cases() as $role) {
        expect($registry->allows($role, 'website.manage'))
            ->toBe(in_array($role, [Role::Principal, Role::SchoolAdmin], true));
    }
});

it('lets a principal through the website.manage gate and refuses a facilitator', function (): void {
    [$a] = twoSchools();
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);

    ActsInSchool::signedIn($a, $principal);
    expect(Gate::forUser($principal)->allows('website.manage'))->toBeTrue();

    ActsInSchool::signedIn($a, $facilitator);
    expect(Gate::forUser($facilitator)->allows('website.manage'))->toBeFalse();
});

it('switches the website on from its start page', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    expect(websiteIsOn())->toBeFalse();

    $started = Livewire::test(Start::class)->assertSee(__('website.start.switch_on'))->call('save');
    $started->assertHasNoErrors();
    $started->assertRedirect(route('website.start', ['school' => $a]));
    expect(websiteIsOn())->toBeTrue();
    Livewire::test(Start::class)->assertSee(__('website.start.on'))->assertDontSee(__('website.start.switch_on'));

    // Switched off by the school admin from the Settings modules screen, the start page leaves it off (R2) and says so.
    app(SwitchModule::class)->handle('website', false);
    app(SwitchWebsiteOn::class)->handle();
    expect(websiteIsOn())->toBeFalse();
    Livewire::test(Start::class)->assertSee(__('website.start.off_hint'));

    // The start page answers over HTTP to the school admin while the website is off (it carries no module:website).
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    ActsInSchool::none();
    http()->actingAs($admin)->get("/s/{$a->slug}/website/start")->assertOk()->assertSee(__('website.start.title'));
});

it('refuses the start page to a facilitator and an accountant', function (): void {
    [$a] = twoSchools();

    foreach ([Role::Facilitator, Role::Accountant] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        http()->actingAs($user)->get("/s/{$a->slug}/website/start")->assertForbidden();

        ActsInSchool::signedIn($a, $user);
        expect(fn () => app(SwitchWebsiteOn::class)->handle())->toThrow(AuthorizationException::class)
            ->and(websiteIsOn())->toBeFalse();
        ActsInSchool::none();
    }
});

it('shows the Website menu entry only to holders of website.manage', function (): void {
    [$a] = twoSchools();

    foreach (ActsInSchool::grantableRoles() as $role) {
        if (! $role->isStaff()) {
            continue;
        }
        $routes = ScreenPermissions::navRoutes($a, ActsInSchool::userWithRole($a, $role));
        $holds = in_array($role, [Role::Principal, Role::SchoolAdmin], true);

        expect(in_array('website.start', $routes, true))->toBe($holds, "{$role->value} sees the Website entry: ".($holds ? 'no' : 'yes'));
    }
});

it('imports nothing from another module', function (): void {
    $website = collect(ModuleRegistry::all())->firstOrFail(fn (ModuleManifest $manifest): bool => $manifest->key === 'website');

    expect($website->dependsOn)->toBe([])
        ->and(websiteReachesOtherModules(SourceFile::cached(['app/Modules/Website'])))->toBe([]);

    // Canary: a reference to another module, even to the ledger's contracts or by a class name in a string, is caught.
    expect(websiteReachesOtherModules([
        SourceFile::snippet('app/Modules/Website/Actions/X.php', 'namespace App\Modules\Website\Actions; use App\Modules\Ledger\Contracts\Poster; use App\Platform\Settings\SchoolModules; class X { function f() { return app(\'App\\Modules\\People\\Models\\Staff\'); } }'),
    ]))->toBe([
        'app/Modules/Website/Actions/X.php:1 imports [App\Modules\Ledger\Contracts\Poster]',
        'app/Modules/Website/Actions/X.php names [App\Modules\People\Models\Staff]',
    ]);
});

it('labels the permission and the menu group in lang/en.json', function (): void {
    $json = json_decode((string) file_get_contents(lang_path('en.json')), true);
    $strings = is_array($json) ? $json : [];

    foreach (['permission.website.manage', 'ui.nav.group.website', 'settings.roles.group.website', 'website.nav.website', 'modules.website.name'] as $key) {
        expect($strings[$key] ?? null)->toBeString("{$key} is not in lang/en.json");
    }
    expect($strings['settings.roles.group.website'])->toBe('School website');
});
