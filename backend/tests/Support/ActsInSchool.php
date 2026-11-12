<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;

/**
 * Test helper: work inside a school. Request-level helpers (acting as a user of a school) join here in Task 8.
 */
final class ActsInSchool
{
    public static function as(School $school): School
    {
        app(CurrentSchool::class)->set($school);

        return $school;
    }

    public static function none(): void
    {
        app(CurrentSchool::class)->clear();
    }
}
