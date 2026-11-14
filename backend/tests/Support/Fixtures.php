<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\Fixtures\Http\FixtureThingController;
use Tests\Fixtures\Livewire\FixtureTable;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;

/**
 * Turns the deliberately broken canary fixtures on for one test.
 *
 * Fixtures exist only while a canary test calls `enable()`: it refuses to run outside the
 * test runner, sets FIXTURES=1 for this process and registers the fixture routes (and the fixture
 * permissions, in a registry bound to this application only) on the application the test is using.
 * Every test boots its own application, so the routes and the registry vanish with it; nothing is
 * shared between tests or parallel processes, and the only database work is the fixture-table rows
 * a test's own requests write inside its transaction. `disable()` (run after every guard-rail test)
 * unsets the flag.
 */
final class Fixtures
{
    /** The fixture permissions and grants: asymmetric, so the authorisation walk has allow and deny cells. */
    public const array THINGS_MANIFEST = [
        'key' => 'fixture',
        'tier' => 'feature',
        'permissions' => [
            'fixture.things.view' => 'fixture.things.view',
            'fixture.things.create' => 'fixture.things.create',
        ],
        'roleGrants' => [
            'school_admin' => ['fixture.things.view', 'fixture.things.create'],
            'support' => ['fixture.things.view', 'fixture.things.create'],
            'principal' => ['fixture.things.view'],
            'facilitator' => ['fixture.things.view'],
        ],
        'provider' => GoodServiceProvider::class,
    ];

    public static function enable(): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');

        $registry = new PermissionRegistry([...ModuleRegistry::all(), ModuleManifest::fromArray(self::THINGS_MANIFEST)]);
        app()->instance(PermissionRegistry::class, $registry);
        $registry->defineGates();

        // Canaries for the static route checks.
        // On the school stack but with no `can:` permission: the route authorisation suite must report it.
        Route::middleware(['api', 'auth:sanctum', 'school'])->get('api/v1/schools/{school}/fixture/unguarded', fn (): string => 'unguarded');
        // A permission nobody registered and no tenant middleware: both must be reported.
        Route::get('api/v1/schools/{school}/fixture/guarded', fn (): string => 'guarded')->middleware('can:fixture.view');
        // The web `/s/{school:slug}` shape with no tenant middleware (school.web) and an unregistered permission:
        // the static checks must report both.
        Route::get('s/{school:slug}/fixture', fn (): string => 'web')->middleware('can:fixture.view');
        // Under the web school prefix but with another parameter name, so no school check sees it: the route
        // isolation suite must report it.
        Route::get('s/{schoolSlug}/fixture/stray', fn (): string => 'stray');
        // Not a school route: the walker must leave it out.
        Route::get('api/v1/fixture/public', fn (): string => 'public');

        // The API conventions (CreatesWithClientId, CursorPage) on a fixture table, in the real v1 school stack.
        // These pass every static check, so the dynamic isolation and authorisation walks probe them.
        Route::middleware(['api', 'auth:sanctum', 'school'])->prefix('api/v1/schools/{school}/fixture')->group(function (): void {
            Route::get('things', [FixtureThingController::class, 'index'])->can('fixture.things.view');
            Route::post('things', [FixtureThingController::class, 'store'])->can('fixture.things.create');
            Route::get('things/{thing}', [FixtureThingController::class, 'show'])->can('fixture.things.view');
        });

        // A kit screen (FixtureTable) on the real web school stack: passes every static check, so the dynamic
        // walks probe it, and the Livewire tenancy tests drive its updates.
        Route::middleware(['web', 'auth', 'school.web'])->prefix('s/{school:slug}/fixture')->group(function (): void {
            Route::livewire('things', FixtureTable::class)->middleware('can:fixture.things.view');
        });
    }

    public static function disable(): void
    {
        putenv('FIXTURES');
    }

    public static function enabled(): bool
    {
        return getenv('FIXTURES') === '1' && app()->runningUnitTests();
    }

    /**
     * Manifests of the fixture feature modules.
     *
     * @return list<ModuleManifest>
     */
    public static function modules(): array
    {
        if (! self::enabled()) {
            throw new LogicException('Call Fixtures::enable() first.');
        }

        $manifests = [];

        foreach (['Good', 'Bad'] as $name) {
            $data = require SourceFile::root()."/tests/Fixtures/Modules/{$name}/module.php";
            $manifests[] = ModuleManifest::fromArray(is_array($data) ? $data : []);
        }

        return $manifests;
    }

    /**
     * @return array<string, string>
     */
    public static function livewireRoots(): array
    {
        if (! self::enabled()) {
            throw new LogicException('Call Fixtures::enable() first.');
        }

        return LivewireWalker::FIXTURES;
    }
}
