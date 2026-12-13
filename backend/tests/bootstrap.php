<?php

declare(strict_types=1);

use Tests\Support\TestDatabaseName;

// PHPUnit's bootstrap (phpunit.xml): the test database is sms_test, or TEST_DB_NAME's sms_test_<letters> in a second
// worktree. Set here rather than as a forced <env> line, so one worktree's run never reaches the other's database.

require dirname(__DIR__).'/vendor/autoload.php';

TestDatabaseName::apply(TestDatabaseName::resolve());
