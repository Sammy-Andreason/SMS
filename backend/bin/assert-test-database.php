<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

// Run by `composer test` before `migrate:fresh`, which drops every table. Boots the
// app exactly as `artisan --env=testing` does, opens each real connection and asks
// Postgres which database the write and read PDOs actually reached, so no env, URL
// or read/write override can point the destructive step at the development database.

$base = dirname(__DIR__);

if (! is_file($base.'/.env.testing')) {
    fwrite(STDERR, "Refusing to run: .env.testing is missing. Copy .env.testing.example to .env.testing.\n");
    exit(1);
}

try {
    require $base.'/vendor/autoload.php';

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

    foreach (['pgsql_owner', 'pgsql'] as $connection) {
        $db = DB::connection($connection);

        foreach (['write' => $db->getPdo(), 'read' => $db->getReadPdo()] as $side => $pdo) {
            $statement = $pdo->query('select current_database()');
            $database = $statement === false ? false : $statement->fetchColumn();

            if ($database !== 'sms_test') {
                fwrite(STDERR, "Refusing to run: connection [{$connection}] ({$side}) reached ".var_export($database, true).", not 'sms_test'.\n");
                exit(1);
            }
        }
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
