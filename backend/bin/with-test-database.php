<?php

declare(strict_types=1);

use Tests\Support\TestDatabaseName;

// `php bin/with-test-database.php artisan migrate:fresh ...` (composer test-db): runs PHP with the given arguments,
// with DB_DATABASE set to the test database (sms_test, or TEST_DB_NAME's sms_test_<letters>), and passes its exit
// code through. `artisan --env=testing` alone would read `.env.testing`'s sms_test even in a second worktree.

$base = dirname(__DIR__);

require $base.'/vendor/autoload.php';

try {
    $name = TestDatabaseName::resolve();
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}

TestDatabaseName::apply($name);

$arguments = array_values(array_slice(array_filter((array) ($_SERVER['argv'] ?? []), is_string(...)), 1));

if ($arguments === []) {
    fwrite(STDERR, "Usage: php bin/with-test-database.php <php arguments...>\n");
    exit(1);
}

$process = proc_open([PHP_BINARY, ...$arguments], [STDIN, STDOUT, STDERR], $pipes, $base, getenv());

if ($process === false) {
    fwrite(STDERR, "Could not start PHP.\n");
    exit(1);
}

exit(proc_close($process));
