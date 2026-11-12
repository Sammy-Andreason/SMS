<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

// Parallel database setup is done by Tests\Support\ParallelDatabase (clones of the
// migrated sms_test), not by Laravel's built-in handling, which cannot create databases as sms_app.
$_SERVER['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = '1';

// The schema is migrated once per run by `composer test` (see composer.json), so
// tests wrap themselves in a transaction instead of refreshing the database.
pest()->extend(TestCase::class)
    ->use(DatabaseTransactions::class)
    ->in('Platform', 'Feature', 'Unit');
