<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Events;

use App\Platform\Tenancy\Models\School;

/**
 * A container (request, job, command) began working for $school: fired by CurrentSchool::set() once the school is
 * current and row-level security reads it, outside any transaction. For a module's work that must be done before
 * anything is read for the school that day (People turns leaving days that have passed into leavings). A listener
 * must be cheap when it has nothing to do: this fires on every request.
 */
final readonly class SchoolEntered
{
    public function __construct(public School $school) {}
}
