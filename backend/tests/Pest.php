<?php

declare(strict_types=1);

use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeSmsSender;
use Tests\Support\Fixtures;
use Tests\TestCase;

// Parallel database setup is done by Tests\Support\ParallelDatabase (clones of the
// migrated sms_test), not by Laravel's built-in handling, which cannot create databases as sms_app.
$_SERVER['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = '1';

// The schema is migrated once per run by `composer test` (see composer.json), so
// tests wrap themselves in a transaction instead of refreshing the database.
pest()->extend(TestCase::class)
    ->use(DatabaseTransactions::class)
    ->in('Platform', 'Feature', 'Unit', 'GuardRails');

// School switches are refused inside a transaction; the wrapper's own transaction is the baseline.
pest()->beforeEach(function (): void {
    CurrentSchool::useTransactionBaseline(DB::transactionLevel());
})->in('Platform', 'Feature', 'Unit', 'GuardRails');

// Canary fixtures (routes, modules) are switched on per test by Tests\Support\Fixtures::enable().
pest()->afterEach(function (): void {
    Fixtures::disable();
})->in('GuardRails');

/** The `app.school_id` setting of the default database connection ('' when cleared or never set). */
function dbSchoolSetting(): string
{
    $value = DB::scalar("select current_setting('app.school_id', true)");

    return is_string($value) ? $value : '';
}

/**
 * Two persisted schools.
 *
 * @return array{0: School, 1: School}
 */
function twoSchools(): array
{
    return [School::factory()->create(), School::factory()->create()];
}

/**
 * Raw query helpers, typed so tests can assert on catalogue rows.
 *
 * @param  list<mixed>  $bindings
 * @return list<array<string, mixed>>
 */
function dbRows(string $sql, array $bindings = []): array
{
    $rows = [];

    foreach (DB::select($sql, $bindings) as $row) {
        $columns = [];

        foreach (is_object($row) ? get_object_vars($row) : [] as $name => $value) {
            $columns[(string) $name] = $value;
        }

        $rows[] = $columns;
    }

    return $rows;
}

/**
 * @param  list<mixed>  $bindings
 * @return array<string, mixed>
 */
function dbRow(string $sql, array $bindings = []): array
{
    return dbRows($sql, $bindings)[0] ?? [];
}

/**
 * The first column of every row, as strings.
 *
 * @param  list<mixed>  $bindings
 * @return list<string>
 */
function dbStrings(string $sql, array $bindings = []): array
{
    return array_map(
        fn (array $row): string => is_string($value = reset($row)) ? $value : (string) json_encode($value),
        dbRows($sql, $bindings),
    );
}

/** Swaps the SMS gateway for a recorder. */
function fakeSmsInstall(): FakeSmsSender
{
    $fake = new FakeSmsSender;
    app()->instance(FakeSmsSender::class, $fake);
    app()->instance(SmsSender::class, $fake);

    return $fake;
}

/** The recorder installed by fakeSmsInstall(). */
function fakeSms(): FakeSmsSender
{
    return app(FakeSmsSender::class);
}
