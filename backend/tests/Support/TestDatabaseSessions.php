<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

/**
 * Sessions on the test database (sms_test and its parallel clones sms_test_<n>). bin/assert-test-database.php
 * refuses to migrate while one that is not its own is open: migrate:fresh would drop the tables under another
 * run (`composer test`, `composer mutate`), and a mutant killed by that breakage would count as caught.
 */
final class TestDatabaseSessions
{
    /**
     * The backend pids of the sessions on the test database other than $ours.
     *
     * @param  list<int>  $ours
     * @return list<int>
     */
    public static function others(PDO $pdo, array $ours): array
    {
        // Another role's session shows its database and user, but not its backend_type; a background worker
        // (autovacuum) has no user.
        $statement = $pdo->prepare(
            "select pid from pg_stat_activity where usename is not null and (datname = 'sms_test' or datname like 'sms\\_test\\_%') and not (pid = any(?::int[])) order by pid",
        );
        $statement->execute(['{'.implode(',', $ours).'}']);

        return array_values(array_map(fn (mixed $pid): int => is_numeric($pid) ? (int) $pid : 0, $statement->fetchAll(PDO::FETCH_COLUMN)));
    }
}
