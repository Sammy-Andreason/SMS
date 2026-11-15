<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Models\School;
use Closure;
use Throwable;

/**
 * Every active school in turn, each inside its own context (CurrentSchool::run), between transactions, in slug order.
 * A school whose callback throws is reported and the run carries on with the rest: one school's failure must not stop
 * a nightly run for every school after it. Used by ForEachSchool and SchoolCommand --all-schools.
 */
final class ActiveSchools
{
    /**
     * @param  Closure(School): void  $each
     * @param  (Closure(School, Throwable): void)|null  $failed  told of each failure, after it is reported
     * @return int how many schools failed
     */
    public static function each(Closure $each, ?Closure $failed = null): int
    {
        $current = app(CurrentSchool::class);
        $current->assertCanSwitch('run for every school');
        $failures = 0;

        foreach (School::query()->active()->orderBy('slug')->get() as $school) {
            try {
                $current->run($school, fn () => $each($school));
            } catch (Throwable $e) {
                report($e);
                $failures++;

                if ($failed !== null) {
                    $failed($school, $e);
                }
            }
        }

        return $failures;
    }
}
