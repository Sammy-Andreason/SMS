<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\RoleRules;
use App\Platform\Authorization\SyncRolePermissions;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\SettingDefinitions;
use App\Platform\Settings\Settings;
use App\Platform\Ui\Navigation;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\Fixtures\Http\FixtureStampController;
use Tests\Fixtures\Http\FixtureThingController;
use Tests\Fixtures\Livewire\FixtureTable;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;
use Tests\Fixtures\Reports\FixtureReport;
use Tests\Fixtures\Settings\FixtureSettingGuard;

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
        'reports' => [FixtureReport::class],
        'provider' => GoodServiceProvider::class,
    ];

    /** The permission that approves a FixtureVoucher, held by the principal only (enableApprovals). */
    public const string VOUCHER_APPROVE = 'voucher.approve';

    /** The money setting at or below which a FixtureVoucher needs no approval: Nu. 10,000 by default. */
    public const string VOUCHER_LIMIT = 'voucher.approval_limit';

    /** The fixture module behind FixtureVoucher: its approve permission and its approval limit. */
    public const array VOUCHERS_MANIFEST = [
        'key' => 'voucher',
        'tier' => 'feature',
        'permissions' => [self::VOUCHER_APPROVE => self::VOUCHER_APPROVE],
        'roleGrants' => ['principal' => [self::VOUCHER_APPROVE]],
        'settings' => [self::VOUCHER_LIMIT => ['type' => 'money', 'default' => 1_000_000]],
        'provider' => GoodServiceProvider::class,
    ];

    /** The fixture module behind the Notifier tests: one SMS type and one email type (no email channel yet). */
    public const array NOTICES_MANIFEST = [
        'key' => 'notice',
        'tier' => 'feature',
        'notifications' => [
            'notice.reminder' => ['channels' => ['sms']],
            'notice.letter' => ['channels' => ['email']],
            'notice.alert' => ['channels' => ['inbox', 'push', 'email']],
            'notice.ping' => ['channels' => ['inbox', 'push']],
        ],
        'provider' => GoodServiceProvider::class,
    ];

    /**
     * The fixture module behind the setting guard tests (pilot plan B1.2): two int settings anyone may save, kept in
     * order by FixtureSettingGuard.
     */
    public const array GUARDED_MANIFEST = [
        'key' => 'guarded',
        'tier' => 'feature',
        'settings' => [
            'guarded.low' => ['type' => 'int', 'default' => 1],
            'guarded.high' => ['type' => 'int', 'default' => 10],
        ],
        'settingGuards' => [FixtureSettingGuard::class],
        'provider' => GoodServiceProvider::class,
    ];

    /** The container key of the fixture manifests bound in this application. */
    private const string BOUND = 'tests.fixture_manifests';

    public static function enable(): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');

        self::bindManifests([ModuleManifest::fromArray(self::THINGS_MANIFEST)]);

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

    /**
     * The fixture things module and one route behind the `idempotent` middleware, on the real v1 school stack:
     * POST /api/v1/schools/{school}/fixture/stamp (FixtureStampController). Separate from enable(), so the route
     * walks there never post to it without a key.
     */
    public static function enableIdempotency(): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');

        self::bindManifests([ModuleManifest::fromArray(self::THINGS_MANIFEST)]);

        Route::middleware(['api', 'auth:sanctum', 'school'])->prefix('api/v1/schools/{school}/fixture')->group(function (): void {
            Route::post('stamp', FixtureStampController::class)->middleware('idempotent')->can('fixture.things.create')->name('fixture.stamp');
        });
        Route::getRoutes()->refreshNameLookups();
    }

    /**
     * The two switchable fixture modules (tests/Fixtures/Modules/Anchor and Annex) beside the real ones, for this
     * test's application only: the permission registry, navigation, settings and module switches are rebound with
     * them, and Annex's three web routes are registered as a module's routes are (tagged with its key):
     *  - `annex.start`  /s/{school}/annex/start, its start route: annex.setup.manage and no `module:` (exempt);
     *  - `annex.things` /s/{school}/annex/things, a kit screen (FixtureTable) behind `module:annex`;
     *  - `annex.stray`  /s/{school}/annex/stray, the canary: a module route without `module:annex`;
     *  - `annex.backwards` /s/{school}/annex/backwards, the canary that runs `module:annex` before its `can:`.
     * enable() and this one may both be called: the permission registry then holds both sets of fixture manifests.
     * Separate from enable(), so the canaries and the role x route matrix there never see them.
     */
    public static function enableSwitchableModules(): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');

        self::bindManifests(self::switchableModules());

        Route::middleware(['web', 'auth', 'school.web'])->prefix('s/{school:slug}/annex')->metadata(['module' => 'annex'])->group(function (): void {
            Route::get('start', fn (): string => 'start')->middleware('can:annex.setup.manage')->name('annex.start');
            Route::livewire('things', FixtureTable::class)->middleware(['can:annex.view', 'module:annex'])->name('annex.things');
            Route::get('stray', fn (): string => 'stray')->middleware('can:annex.view')->name('annex.stray');
            // The second canary: `module:` before `can:`, so the module's state would answer before the permission.
            Route::get('backwards', fn (): string => 'backwards')->middleware(['module:annex', 'can:annex.view'])->name('annex.backwards');
        });
        // Names given after a route is added are looked up only once the collection refreshes them.
        Route::getRoutes()->refreshNameLookups();
    }

    /**
     * The voucher fixture module (VOUCHERS_MANIFEST) beside the real ones, for this test's application only, so a
     * FixtureVoucher's approval rule names a registered permission and setting.
     */
    public static function enableApprovals(): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');

        self::bindManifests([ModuleManifest::fromArray(self::VOUCHERS_MANIFEST)]);
    }

    /**
     * The guarded fixture module (GUARDED_MANIFEST) beside the real ones, for this test's application only, with
     * FixtureSettingGuard's record of calls emptied.
     */
    public static function enableSettingGuard(): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');
        FixtureSettingGuard::$calls = [];

        self::bindManifests([ModuleManifest::fromArray(self::GUARDED_MANIFEST)]);
    }

    /**
     * The fixture module that needs the real ledger (tests/Fixtures/Modules/NeedsLedger: requires `ledger`, ready
     * once Books setup is complete) beside the real ones, for this test's application only (plan note N1).
     */
    public static function enableNeedsLedger(): void
    {
        self::enableFixtureModule('NeedsLedger');
    }

    /** The notice fixture module (NOTICES_MANIFEST) beside the real ones, for this test's application only. */
    public static function enableNotifications(): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');

        self::bindManifests([ModuleManifest::fromArray(self::NOTICES_MANIFEST)]);
    }

    /**
     * Binds, for this application, a ModuleList of the real manifests plus every fixture manifest bound so far and
     * $extra (once each, by key), and drops what was built from the old one (the permission registry, whose gates
     * are defined again, the role rules, navigation, the setting definitions, and the request's settings and module
     * switches), so each is rebuilt from the new list when next asked for. Then syncs every school's roles
     * (SyncRolePermissions), so a school made before this call holds the fixture modules' grants. The sync seeds
     * the built-in roles first: a school made quietly (createQuietly, no roles) before this call gains its five.
     *
     * @param  list<ModuleManifest>  $extra
     */
    private static function bindManifests(array $extra): void
    {
        $bound = app()->bound(self::BOUND) ? app(self::BOUND) : [];
        $byKey = [];
        foreach ([...(is_array($bound) ? $bound : []), ...$extra] as $manifest) {
            if ($manifest instanceof ModuleManifest) {
                $byKey[$manifest->key] = $manifest;
            }
        }
        $fixtures = array_values($byKey);
        app()->instance(self::BOUND, $fixtures);

        app()->instance(ModuleList::class, new ModuleList([...ModuleRegistry::all(), ...$fixtures]));
        foreach ([PermissionRegistry::class, RoleRules::class, Navigation::class, SettingDefinitions::class, Settings::class, SchoolModules::class, ReportRegistry::class] as $built) {
            app()->forgetInstance($built);
        }
        app(PermissionRegistry::class)->defineGates();
        // Schools made before this call gain the fixture modules' grants, as a release's reach every school.
        app(SyncRolePermissions::class)->syncEverySchool();
    }

    /**
     * Manifests of the switchable fixture modules: Anchor, then Annex (which requires Anchor).
     *
     * @return list<ModuleManifest>
     */
    public static function switchableModules(): array
    {
        $manifests = [];

        foreach (['Anchor', 'Annex'] as $name) {
            $data = require SourceFile::root()."/tests/Fixtures/Modules/{$name}/module.php";
            $manifests[] = ModuleManifest::fromArray(is_array($data) ? $data : [], SourceFile::root()."/tests/Fixtures/Modules/{$name}");
        }

        return $manifests;
    }

    /** Binds the fixture module in tests/Fixtures/Modules/$dir beside the real ones, for this test's application only. */
    private static function enableFixtureModule(string $dir): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');

        $path = SourceFile::root()."/tests/Fixtures/Modules/{$dir}";
        $data = require $path.'/module.php';
        self::bindManifests([ModuleManifest::fromArray(is_array($data) ? $data : [], $path)]);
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
