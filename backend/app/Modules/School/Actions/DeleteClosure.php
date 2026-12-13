<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\SchoolClosure;
use App\Platform\Authorization\AccessContext;

/**
 * Takes a holiday or a break off the current school's calendar. Needs school.calendar.manage on the request's own
 * access. A closure is a calendar entry nothing references, so its row is deleted; the audit keeps it
 * (`school.closure.deleted`, the row as it was).
 */
final readonly class DeleteClosure
{
    public function handle(SchoolClosure $closure): void
    {
        AccessContext::require(SaveClosure::PERMISSION);

        $closure->delete();
    }
}
