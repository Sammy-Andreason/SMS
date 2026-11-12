<?php

declare(strict_types=1);

// Run by `composer test` before `migrate:fresh`, which drops every table. Refuses
// to continue unless .env.testing exists and targets the sms_test database, so a
// missing file can never fall back to .env and wipe the development database.

$file = dirname(__DIR__).'/.env.testing';

if (! is_file($file)) {
    fwrite(STDERR, "Refusing to run: .env.testing is missing. Copy .env.testing.example to .env.testing.\n");
    exit(1);
}

$database = null;
foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if (preg_match('/^\s*DB_DATABASE\s*=\s*["\']?([^"\'#\s]*)/', $line, $match) === 1) {
        $database = $match[1];
    }
}

if ($database !== 'sms_test') {
    fwrite(STDERR, 'Refusing to run: .env.testing must set DB_DATABASE=sms_test, found '.var_export($database, true).".\n");
    exit(1);
}
