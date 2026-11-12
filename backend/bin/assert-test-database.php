<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Run by `composer test` before `migrate:fresh`, which drops every table. Boots the
// app exactly as `artisan --env=testing` does and checks the databases Laravel will
// really connect to (after .env.testing, the process environment and DB_URL parsing),
// so no env quirk can point the destructive step at the development database.

$base = dirname(__DIR__);

if (! is_file($base.'/.env.testing')) {
    fwrite(STDERR, "Refusing to run: .env.testing is missing. Copy .env.testing.example to .env.testing.\n");
    exit(1);
}

require $base.'/vendor/autoload.php';

$_SERVER['argv'] = ['artisan', '--env=testing'];

$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

foreach (['pgsql_owner', 'pgsql'] as $connection) {
    $database = DB::connection($connection)->getConfig('database');

    if ($database !== 'sms_test') {
        fwrite(STDERR, "Refusing to run: connection [{$connection}] targets ".var_export($database, true).", not 'sms_test'.\n");
        exit(1);
    }
}
