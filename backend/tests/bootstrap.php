<?php

declare(strict_types=1);

use Tests\Support\TestDatabaseName;

// PHPUnit's bootstrap (phpunit.xml): the test database is sms_test, or TEST_DB_NAME's sms_test_<letters> in a second
// worktree. Set here rather than as a forced <env> line, so one worktree's run never reaches the other's database.

require dirname(__DIR__).'/vendor/autoload.php';

TestDatabaseName::apply(TestDatabaseName::resolve());

// The serial run's memory limit (composer.json's `test` script sets SMS_SERIAL_MEMORY_LIMIT): one process runs every
// test, and what PHPUnit and Pest keep of each finished test grows its heap by about 200 MB over the suite, under the
// guard rails' parsed source (several hundred MB in ArchitectureTest), which outgrew phpunit.xml's 1G at about 3800
// tests (Stage 2 part 1 fix wave, S271). phpunit.xml's <ini> has already run, so this overrides it. A parallel worker
// (PARATEST set) takes it too (merge of Stage 2 into the pilot plan, ruling R173): a worker is long-lived and runs its
// share of the files one after another, and with both lines' code the worker that reached ArchitectureTest outgrew 1G.
$serialLimit = getenv('SMS_SERIAL_MEMORY_LIMIT');
if (is_string($serialLimit) && $serialLimit !== '') {
    ini_set('memory_limit', $serialLimit);
}
