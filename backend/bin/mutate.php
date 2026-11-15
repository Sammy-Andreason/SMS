<?php

declare(strict_types=1);

use Tests\Support\MutationScope;

// Run by `composer mutate` (and the CI `mutation` job) after the test database is migrated: Pest's mutation testing
// over Tests\Support\MutationScope, with the arguments it gives, plus any passed here (`composer mutate -- --no-cache`).
// The scope is kept in that one class, not in composer.json, which holds no `--path` (MigrationSourcesTest).

$base = dirname(__DIR__);

require $base.'/vendor/autoload.php';

$passed = array_values(array_filter(array_slice((array) ($_SERVER['argv'] ?? []), 1), is_string(...)));

$process = proc_open(
    [PHP_BINARY, $base.'/vendor/bin/pest', ...MutationScope::pestArguments(), ...$passed],
    [STDIN, STDOUT, STDERR],
    $pipes,
    $base,
);

exit($process === false ? 1 : proc_close($process));
