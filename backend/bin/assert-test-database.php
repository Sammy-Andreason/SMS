<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConfigurationUrlParser;

// Run by `composer test` before `migrate:fresh`, which drops every table. Boots the
// app exactly as `artisan --env=testing` does and checks the databases Laravel will
// really connect to (after .env.testing, the process environment and DB_URL parsing), without connecting,,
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

// A cached config would hide what `.env.testing` and the shell actually say.
if ($app->configurationIsCached()) {
    fwrite(STDERR, "Refusing to run: configuration is cached. Run `php artisan config:clear`.\n");
    exit(1);
}

foreach (['pgsql_owner', 'pgsql'] as $connection) {
    // Resolve the way DatabaseManager does (DB_URL wins over DB_DATABASE) without connecting.
    $config = $app->make('config')->get("database.connections.{$connection}");
    $config = (new ConfigurationUrlParser)->parseConfiguration(is_array($config) ? $config : []);
    $database = $config['database'] ?? null;

    if ($database !== 'sms_test') {
        fwrite(STDERR, "Refusing to run: connection [{$connection}] targets ".var_export($database, true).", not 'sms_test'.\n");
        exit(1);
    }
}
