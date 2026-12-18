<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Ledger\OpenLeaveYear;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\StartingLeaveTypes;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * "Grant now" on the Balances screen (plan L2, T21): opens the current leave year for every staff member not archived
 * who has joined, as the daily run does (OpenLeaveYear::everyone), seeding the starting types first for a school with
 * none (T50). A school's first opening is this deliberate step, so its leave types stay editable until it is confirmed;
 * after it the daily run opens joiners, new types and each new year. Pressed again it opens only what is not opened
 * yet. Needs leave.types.manage. Answers the year opened; when the year is opened for nobody, because no staff member
 * has joined or no leave type has a policy in force that year, it says so (`leave.balances.nothing_to_grant`, review
 * I1) instead of reporting a grant.
 */
final readonly class GrantLeaveYear
{
    public function __construct(
        private CurrentSchool $current,
        private StartingLeaveTypes $types,
        private OpenLeaveYear $open,
        private LeavePolicies $policies,
    ) {}

    public function handle(): int
    {
        $this->current->require();
        AccessContext::require(LeavePermission::TYPES_MANAGE);

        $this->types->seedIfNone();
        $year = $this->policies->currentYear();
        $this->open->everyone($year);

        if (! $this->policies->isOpenedForAnyone($year)) {
            // The year reads the same as a number: the cast is for the type checker (mutant ignored).
            throw new FieldError('grant', 'leave.balances.nothing_to_grant', ['year' => (string) $year]); // @pest-mutate-ignore: RemoveStringCast
        }

        return $year;
    }
}
