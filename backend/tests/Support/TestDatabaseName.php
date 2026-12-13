<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * The name of the database this test run migrates and uses. `sms_test` by default; a second git worktree sets
 * TEST_DB_NAME=sms_test_<letters> (sms_test_b, say) so its run never drops the tables under the first one's.
 * Anything else is refused: the dev database `sms`, the demo `sms_demo`, and a parallel clone's name
 * (sms_test_<n>, sms_test_b_<n>), which ParallelDatabase drops at the end of a run.
 *
 * Read by tests/bootstrap.php, bin/assert-test-database.php and bin/with-test-database.php; each applies it to
 * DB_DATABASE before the app boots, so it wins over `.env.testing`.
 */
final class TestDatabaseName
{
    public const string DEFAULT = 'sms_test';

    public const string PATTERN = '/\Asms_test(_[a-z]{1,16})?\z/';

    public static function resolve(): string
    {
        $name = getenv('TEST_DB_NAME');

        if ($name === false || $name === '') {
            return self::DEFAULT;
        }

        if (preg_match(self::PATTERN, $name) !== 1) {
            throw new RuntimeException('Refusing to run: TEST_DB_NAME must be sms_test or sms_test_<letters>.');
        }

        return $name;
    }

    /** Sets DB_DATABASE everywhere Laravel's env repository reads it, as the old forced phpunit.xml line did. */
    public static function apply(string $name): void
    {
        putenv("DB_DATABASE={$name}");
        $_ENV['DB_DATABASE'] = $name;
        $_SERVER['DB_DATABASE'] = $name;
    }

    /** A Postgres `~` pattern for the database and its parallel clones (`{$name}_<n>`), and nothing else. */
    public static function sessionsRegex(string $name): string
    {
        return '^'.$name.'(_[0-9]+)?$';
    }
}
