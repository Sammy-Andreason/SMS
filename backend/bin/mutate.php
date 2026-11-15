<?php

declare(strict_types=1);

use Tests\Support\MutationScope;

// Run by `composer mutate` (and the CI `mutation` job) after `test-db` has migrated the test database: Pest's
// mutation testing over Tests\Support\MutationScope, plus any arguments passed (`composer mutate -- --no-cache`).
// The scope lives in that one class, not in composer.json, which holds no `--path` (MigrationSourcesTest). After a
// passing run it fails on a file in scope that no test executed, which --covered-only would let through unseen.

$base = dirname(__DIR__);

require $base.'/vendor/autoload.php';

chdir($base);
$clover = sys_get_temp_dir().'/sms-mutate-clover-'.getmypid().'.xml';
$passed = array_slice(array_filter((array) ($_SERVER['argv'] ?? []), is_string(...)), 1);

passthru(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, 'vendor/bin/pest', ...MutationScope::pestArguments($clover), ...$passed])), $exit);

if ($exit === 0) {
    $unexecuted = MutationScope::unexecutedFiles((string) file_get_contents($clover));

    foreach ($unexecuted as $file) {
        fwrite(STDERR, "No test executes {$file}, so it has no mutant to kill: add the tests that run it.\n");
    }

    $exit = $unexecuted === [] ? 0 : 1;
}

if (is_file($clover)) {
    unlink($clover);
}

exit($exit);
