<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;

final class Numbers
{
    /** Numbering::next() as $school, in its own transaction (a savepoint inside the test's wrapper). */
    public static function next(School $school, string $counterKey = 'fees.receipt', string $scope = '2027'): int
    {
        return inSchool($school, fn (): int => DB::transaction(fn (): int => app(Numbering::class)->next($counterKey, $scope)));
    }
}
