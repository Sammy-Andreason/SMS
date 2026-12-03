<?php

declare(strict_types=1);

namespace App\Platform\Database;

use App\Platform\Http\DryRunCheck;
use RuntimeException;

/**
 * The pilot dry run fails closed (C16 fix round 2, re-review R-M2): in the dry-run environment (APP_ENV=dryrun) the
 * app does not boot, console or web, unless every database it connects to is a dry run's (`sms_dryrun_…`). A copied
 * .env.dryrun whose DB_DATABASE was left as `sms`, or a missing .env.dryrun (Laravel then reads .env), stops at once,
 * before a migration or a receipt reaches the real database.
 */
final class DryRunDatabases
{
    public const string PREFIX = 'sms_dryrun_';

    /** @param  list<mixed>  $databases  each connection's configured database */
    public static function check(string $environment, array $databases): void
    {
        if ($environment !== DryRunCheck::ENVIRONMENT) {
            return;
        }
        foreach ($databases as $database) {
            if (! is_string($database) || ! str_starts_with($database, self::PREFIX) || $database === self::PREFIX) {
                throw new RuntimeException('APP_ENV=dryrun runs only on a database named '.self::PREFIX.'<name>, not ['.(is_string($database) ? $database : '').']: set DB_DATABASE in .env.dryrun.');
            }
        }
    }
}
