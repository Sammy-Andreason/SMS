<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestDatabaseName;
use Tests\Support\TestDatabaseSessions;

// Run by `composer test` before `migrate:fresh`, which drops every table. Boots the
// app exactly as `artisan --env=testing` does, opens each real connection and asks
// Postgres which database the write and read PDOs actually reached, so no env, URL
// or read/write override can point the destructive step at the development database.
// The expected name is sms_test, or TEST_DB_NAME's sms_test_<letters> in a second
// worktree (Tests\Support\TestDatabaseName); it is applied to DB_DATABASE first, as
// bin/with-test-database.php does for the migrate:fresh that follows.

$base = dirname(__DIR__);

if (! is_file($base.'/.env.testing')) {
    fwrite(STDERR, "Refusing to run: .env.testing is missing. Copy .env.testing.example to .env.testing.\n");
    exit(1);
}

require $base.'/vendor/autoload.php';

try {
    $name = TestDatabaseName::resolve();
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}

TestDatabaseName::apply($name);

try {
    $_SERVER['argv'] = ['artisan', '--env=testing'];

    $app = require $base.'/bootstrap/app.php';

    if (! $app instanceof Application) {
        throw new RuntimeException('bootstrap/app.php did not return an Application.');
    }

    $app->make(Kernel::class)->bootstrap();

    // A cached config would hide what `.env.testing` and the shell actually say.
    if ($app->configurationIsCached()) {
        fwrite(STDERR, "Refusing to run: configuration is cached. Run `php artisan config:clear`.\n");
        exit(1);
    }

    $ours = []; // this script's own sessions, for the check below
    foreach (['pgsql_owner', 'pgsql'] as $connection) {
        $db = DB::connection($connection);

        foreach (['write' => $db->getPdo(), 'read' => $db->getReadPdo()] as $side => $pdo) {
            $statement = $pdo->query('select current_database(), pg_backend_pid()');
            $row = $statement === false ? false : $statement->fetch(PDO::FETCH_NUM);
            [$database, $pid] = is_array($row) ? $row : [false, 0];
            $ours[] = is_int($pid) ? $pid : 0;

            if ($database !== $name) {
                fwrite(STDERR, "Refusing to run: connection [{$connection}] ({$side}) reached ".var_export($database, true).", not '{$name}'.\n");
                exit(1);
            }
        }
    }

    // One run at a time (Tests\Support\TestDatabaseSessions says why).
    $others = TestDatabaseSessions::others(DB::connection('pgsql_owner')->getPdo(), $ours, $name);

    if ($others !== []) {
        fwrite(STDERR, "Refusing to run: another session is using the test database {$name} (backend pid ".implode(', ', $others)."). Wait for the other test run to finish.\n");
        exit(1);
    }

    // The app needs PostgreSQL 16 or newer: the kit table checks a client's cursor with pg_input_is_valid().
    $version = DB::connection('pgsql')->scalar('show server_version_num');

    if (! is_numeric($version) || (int) $version < 160000) {
        fwrite(STDERR, 'Refusing to run: PostgreSQL 16 or newer is required; this server reports '.var_export($version, true).".\n");
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Refusing to run: could not verify the test database: '.$e->getMessage()."\n");
    exit(1);
}
