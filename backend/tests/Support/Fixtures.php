<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Modules\ModuleManifest;
use Illuminate\Support\Facades\Route;
use LogicException;

/**
 * Turns the deliberately broken canary fixtures on for one test.
 *
 * Fixtures exist only while a canary test calls `enable()`: it refuses to run outside the
 * test runner, sets FIXTURES=1 for this process and registers the fixture routes on the
 * application the test is using. Every test boots its own application, so the routes
 * vanish with it; nothing is shared between tests or parallel processes, and nothing
 * touches the database, so the DatabaseTransactions wrapper is unaffected.
 * `disable()` (run after every guard-rail test) unsets the flag.
 */
final class Fixtures
{
    public static function enable(): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Fixtures can only be enabled while running tests.');
        }

        putenv('FIXTURES=1');

        // Unguarded: no `can:` middleware. The canary the route authorisation suite must report.
        Route::get('api/v1/schools/{school}/fixture/unguarded', fn (): string => 'unguarded');
        // Guarded API route and a web route in the `/s/{school:slug}` shape, so the walker is shown to see both.
        Route::get('api/v1/schools/{school}/fixture/guarded', fn (): string => 'guarded')->middleware('can:fixture.view');
        Route::get('s/{school:slug}/fixture', fn (): string => 'web')->middleware('can:fixture.view');
        // Not a school route: the walker must leave it out.
        Route::get('api/v1/fixture/public', fn (): string => 'public');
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
