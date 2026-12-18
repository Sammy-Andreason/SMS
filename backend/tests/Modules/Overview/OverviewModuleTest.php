<?php

declare(strict_types=1);

use App\Modules\Overview\OverviewPermission;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Route;

it('registers the overview module as a feature module with no switch, depending on attendance', function (): void {
    $modules = app(ModuleList::class);
    $manifest = $modules->manifest('overview');

    expect($manifest)->toBeInstanceOf(ModuleManifest::class)
        ->and($manifest?->tier)->toBe(ModuleManifest::TIER_FEATURE)
        ->and($manifest?->isSwitchable())->toBeFalse()
        ->and($manifest?->dependsOn)->toBe(['school', 'people', 'attendance', 'leave'])
        ->and($manifest?->nav)->toBe([])
        ->and(array_keys($manifest->permissions ?? []))->toBe([OverviewPermission::TODAY_VIEW, OverviewPermission::ROLL_CALL_REMIND])
        ->and([OverviewPermission::TODAY_VIEW, OverviewPermission::ROLL_CALL_REMIND])->toBe(['overview.today.view', 'overview.roll_call.remind']);

    // Always on in any school, never on the module switch.
    inSchool(School::factory()->create(), function (): void {
        expect(app(SchoolModules::class)->isOn('overview'))->toBeTrue();
    });
    $switchable = array_map(fn (ModuleManifest $m): string => $m->key, $modules->switchable());
    expect($switchable)->not->toContain('overview');

    // The core tier is still exactly People and School (P37).
    $core = array_values(array_map(fn (ModuleManifest $m): string => $m->key, array_filter($modules->all, fn (ModuleManifest $m): bool => $m->tier === ModuleManifest::TIER_CORE)));
    sort($core);
    expect($core)->toBe(['people', 'school']);

    // Its routes file is loaded, and no overview route carries the module middleware.
    expect($modules->routeFiles('api_v1.php'))->toHaveKey('overview');
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if ($route->getMetadata('module') === 'overview') {
            $switched = array_filter($route->gatherMiddleware(), fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'module:'));
            expect($switched)->toBe([], $route->uri());
        }
    }
});
