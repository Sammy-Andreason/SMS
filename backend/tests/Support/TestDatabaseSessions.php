<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

/**
 * Sessions on the test database $name (sms_test, or a worktree's sms_test_<letters>) and its parallel clones
 * {$name}_<n>. bin/assert-test-database.php refuses to migrate while one that is not its own is open: migrate:fresh
 * would drop the tables under another run (`composer test`, `composer mutate`), and a mutant killed by that breakage
 * would count as caught. Another worktree's database (sms_test_b beside sms_test) is not matched, so two worktrees'
 * runs never block each other.
 */
final class TestDatabaseSessions
{
    /**
     * The backend pids of the sessions on the test database $name or its clones, other than $ours.
     *
     * @param  list<int>  $ours
     * @return list<int>
     */
    public static function others(PDO $pdo, array $ours, string $name): array
    {
        // Another role's session shows its database and user, but not its backend_type; a background worker
        // (autovacuum) has no user.
        $statement = $pdo->prepare(
            'select pid from pg_stat_activity where usename is not null and datname ~ ? and not (pid = any(?::int[])) order by pid',
        );
        $statement->execute([TestDatabaseName::sessionsRegex($name), '{'.implode(',', $ours).'}']);

        return array_values(array_map(fn (mixed $pid): int => is_numeric($pid) ? (int) $pid : 0, $statement->fetchAll(PDO::FETCH_COLUMN)));
    }
}
