<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Models\School;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Every school, active or not, in slug order, each in its own context (CurrentSchool::run) and one transaction. For
 * data migrations and syncs that must reach every school. Unlike ActiveSchools::each, a failure is not caught: it
 * rolls that school back, stops the run and propagates, so a migration that fails in one school is not recorded as
 * run and its rerun finishes the job (ruling R18). The callback must therefore be idempotent.
 */
final class EverySchool
{
    /**
     * @param  Closure(School): void  $each
     * @return int how many schools it ran
     */
    public static function each(Closure $each): int
    {
        $current = app(CurrentSchool::class);
        $current->assertCanSwitch('run for every school');
        $ran = 0;

        foreach (School::query()->orderBy('slug')->get() as $school) {
            $current->run($school, fn () => DB::transaction(fn () => $each($school)));
            $ran++;
        }

        return $ran;
    }
}
