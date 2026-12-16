<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Support\LeaveYear;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;

/** The current school's leave year and the policy in force for a leave type and a year (T14, T17). */
final readonly class LeavePolicies
{
    public const string START_MONTH = 'leave.year_start_month';

    public function __construct(private Settings $settings, private SchoolClock $clock) {}

    /** The version with the greatest effective year at or before $year, or null when none is. */
    public function for(LeaveType $type, int $year): ?LeavePolicyVersion
    {
        return LeavePolicyVersion::query()
            ->where('leave_type_id', $type->id)
            ->where('effective_year', '<=', $year)
            ->orderByDesc('effective_year')
            ->first();
    }

    /**
     * Whether $year was opened for $type for anyone (a leave_year_openings row, ruling T113): its grants are made, so
     * SaveLeaveType then refuses to change that year's policy, whether the version in force is the year's own or one
     * carried from an earlier year.
     */
    public function isOpened(LeaveType $type, int $year): bool
    {
        return LeaveYearOpening::query()->where('leave_type_id', $type->id)->where('leave_year', $year)->exists();
    }

    /**
     * Whether leave year $year is closed for $staffId's $typeId: the year after it was opened for them, which carried
     * its free days forward or let them lapse (OpenLeaveYear). Only a request waiting when it closed is still charged
     * to it (T19); nothing new is (ruling T138).
     */
    public function isClosedFor(string $staffId, string $typeId, int $year): bool
    {
        return LeaveYearOpening::query()->where('staff_id', $staffId)->where('leave_type_id', $typeId)->where('leave_year', $year + 1)->exists();
    }

    /** The month the school's leave year starts on the first of. */
    public function startMonth(): int
    {
        return $this->settings->int(self::START_MONTH);
    }

    /** The leave year today falls in, in the school's time zone. */
    public function currentYear(): int
    {
        return LeaveYear::containing($this->clock->today(), $this->startMonth());
    }
}
