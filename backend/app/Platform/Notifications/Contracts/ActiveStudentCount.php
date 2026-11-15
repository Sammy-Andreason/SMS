<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Contracts;

/**
 * The current school's active students (status `active`), the count the default SMS cap is a rate of (ruling R3).
 * Exactly what owner_usage_counts returns as `students`. Bound by People.
 */
interface ActiveStudentCount
{
    public function current(): int;
}
