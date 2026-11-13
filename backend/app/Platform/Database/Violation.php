<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Database\QueryException;

/**
 * Which constraint a failed write broke, read from the driver's own message. Laravel's QueryException message
 * also carries the SQL, which names columns of every index of the table, so matching on that blames the wrong
 * field (an admission-number clash read as a CID clash). Actions use this to answer a database backstop as the
 * FieldError their own check would have given.
 */
final class Violation
{
    /** The constraint (or the trigger of ours) the database named, or null when it named none. */
    public static function constraint(QueryException $e): ?string
    {
        $driver = $e->getPrevious();

        return $driver === null ? null : self::constraintIn($driver->getMessage());
    }

    public static function is(QueryException $e, string ...$constraints): bool
    {
        return in_array(self::constraint($e), $constraints, true);
    }

    /**
     * PostgreSQL says `... violates <kind> constraint "<name>"`; the triggers BlueprintMacros writes say
     * `ERROR:  <name>: ...`. Only the first line is read: the DETAIL line under it carries row values.
     */
    public static function constraintIn(string $driverMessage): ?string
    {
        $line = strtok($driverMessage, "\n");

        if ($line === false) {
            return null;
        }

        if (preg_match('/ constraint "([A-Za-z0-9_]+)"/', $line, $m) === 1 || preg_match('/ERROR:\s+([a-z0-9_]+): /', $line, $m) === 1) {
            return $m[1];
        }

        return null;
    }
}
