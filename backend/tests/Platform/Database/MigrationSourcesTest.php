<?php

declare(strict_types=1);

use App\Platform\Modules\ModuleRegistry;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestDatabaseName;
use Tests\Support\TestDatabaseSessions;

// One source for migrations (final review I6): `php artisan migrate` and `composer test` both run what the
// migrator has been told about, and the Platform tells it about every module from the registry.

/** @return list<string> */
function migratorPaths(): array
{
    $paths = array_map(fn (string $path): string => (string) realpath($path), [database_path('migrations'), ...app('migrator')->paths()]);
    sort($paths);

    return $paths;
}

it('registers the migration directory of every module that has one, without the module doing anything', function (): void {
    $expected = [];
    foreach (glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: [] as $module) {
        if (is_file($module.'/module.php') && is_dir($module.'/Database/Migrations')) {
            $expected[] = (string) realpath($module.'/Database/Migrations');
        }
    }

    expect($expected)->not->toBeEmpty()
        ->and(ModuleRegistry::migrationPaths())->toBe($expected);

    foreach ($expected as $path) {
        expect(migratorPaths())->toContain($path);
    }
});

it('adds the fixture migrations only while running tests', function (): void {
    expect(migratorPaths())->toContain((string) realpath(base_path('tests/Fixtures/Migrations')));

    $production = fn (): array => array_map(fn (string $path): string => (string) realpath($path), AppServiceProvider::migrationPaths(testing: false));
    expect($production())->not->toContain((string) realpath(base_path('tests/Fixtures/Migrations')))
        ->and($production())->toBe(ModuleRegistry::migrationPaths());
});

it('has run every migration file the migrator knows about', function (): void {
    // `composer test` runs migrate:fresh with no --path, so this is what a plain `php artisan migrate` runs too.
    $files = array_keys(app('migrator')->getMigrationFiles(migratorPaths()));
    $ran = DB::table('migrations')->pluck('migration')->all();
    sort($files);
    sort($ran);

    expect($ran)->toBe($files);
    expect(array_filter($files, fn (string $name): bool => str_contains($name, 'create_staff_table')))->not->toBeEmpty();
});

it('runs the test migration from the registered paths, with no hand-kept path list', function (): void {
    $composer = (string) file_get_contents(base_path('composer.json'));

    expect($composer)->toContain('artisan migrate:fresh --database=pgsql_owner --env=testing --force @no_additional_args');
    expect($composer)->not->toContain('--path');
});

it('sees another session on the test database, and not its own', function (): void {
    // What bin/assert-test-database.php refuses to migrate under: here the owner connection is the other session.
    $app = DB::connection('pgsql')->getPdo();
    $owner = DB::connection('pgsql_owner')->getPdo();
    $pid = fn (PDO $pdo): int => intval(($pdo->query('select pg_backend_pid()') ?: null)?->fetchColumn());

    // Under --parallel the other workers' sessions are there too, so only these two are pinned.
    $others = TestDatabaseSessions::others($app, [$pid($app)], TestDatabaseName::resolve());
    $othersThanBoth = TestDatabaseSessions::others($app, [$pid($app), $pid($owner)], TestDatabaseName::resolve());

    expect(in_array($pid($owner), $others, true))->toBeTrue()
        ->and(in_array($pid($app), $others, true))->toBeFalse()
        ->and(in_array($pid($owner), $othersThanBoth, true))->toBeFalse();
});
