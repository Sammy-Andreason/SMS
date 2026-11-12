<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Gives every parallel test process its own database, cloned from the migrated
 * `sms_test` with `CREATE DATABASE ... TEMPLATE`.
 *
 * Laravel's built-in parallel database handling would create and migrate databases
 * as the default connection (sms_app), which owns nothing and cannot create
 * databases. It is switched off by `LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES`
 * (set in tests/Pest.php) and replaced by this class, which clones as sms_owner
 * over a plain PDO connection to the maintenance database.
 */
final class ParallelDatabase
{
    private const int LOCK_KEY = 7_301_412;

    private static ?string $clone = null;

    /**
     * Point the application's default connection at this process's database.
     * No-op outside parallel runs.
     */
    public static function useFor(Application $app): void
    {
        $token = $_SERVER['TEST_TOKEN'] ?? null;

        if (empty($_SERVER['LARAVEL_PARALLEL_TESTING']) || ! is_string($token) || $token === '') {
            return;
        }

        $default = self::string($app, 'database.default');
        $template = self::string($app, "database.connections.{$default}.database");

        if (self::$clone === null) {
            self::$clone = self::clone($app, $template, "{$template}_{$token}");
        }

        // The owner connection too: tests that commit through it must land in this process's clone, not the template.
        foreach ([$default, 'pgsql_owner'] as $connection) {
            $app->make('config')->set("database.connections.{$connection}.database", self::$clone);
            DB::purge($connection);
        }
    }

    private static function clone(Application $app, string $template, string $clone): string
    {
        $admin = self::adminConnection($app);

        // Processes start together; cloning one template concurrently fails.
        $admin->query('select pg_advisory_lock('.self::LOCK_KEY.')');

        try {
            self::dropDatabase($admin, $clone);
            $admin->exec('create database "'.$clone.'" template "'.$template.'"');
            $admin->exec('revoke all on database "'.$clone.'" from public');
            $admin->exec('grant connect on database "'.$clone.'" to sms_app');
        } catch (Throwable $e) {
            try {
                self::dropDatabase($admin, $clone);
            } catch (Throwable) {
                // Keep the original failure; a leftover clone is replaced on the next run.
            }

            throw $e;
        } finally {
            $admin->query('select pg_advisory_unlock('.self::LOCK_KEY.')');
        }

        // The application container is gone by shutdown, so the closure carries
        // only a fresh PDO connection, not the framework.
        $credentials = self::credentials($app);
        register_shutdown_function(static function () use ($credentials, $clone): void {
            self::dropDatabase(self::connect($credentials), $clone);
        });

        return $clone;
    }

    private static function dropDatabase(PDO $admin, string $name): void
    {
        $admin->exec('drop database if exists "'.$name.'" with (force)');
    }

    private static function adminConnection(Application $app): PDO
    {
        return self::connect(self::credentials($app));
    }

    /**
     * @param  array{dsn: string, username: string, password: string}  $credentials
     */
    private static function connect(array $credentials): PDO
    {
        return new PDO($credentials['dsn'], $credentials['username'], $credentials['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    /**
     * @return array{dsn: string, username: string, password: string}
     */
    private static function credentials(Application $app): array
    {
        $host = self::string($app, 'database.connections.pgsql_owner.host');
        $port = self::string($app, 'database.connections.pgsql_owner.port');

        return [
            'dsn' => "pgsql:host={$host};port={$port};dbname=postgres",
            'username' => self::string($app, 'database.connections.pgsql_owner.username'),
            'password' => self::string($app, 'database.connections.pgsql_owner.password'),
        ];
    }

    private static function string(Application $app, string $key): string
    {
        $value = $app->make('config')->get($key);

        if (is_int($value)) {
            return (string) $value;
        }

        if (! is_string($value) || $value === '') {
            throw new RuntimeException("Config [{$key}] must be set for parallel testing.");
        }

        return $value;
    }
}
