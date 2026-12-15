<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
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
     * Whether $type's own version for exactly $year was used by a year opening: SaveLeaveType then refuses to change
     * that year's policy. A version carried from an earlier year does not count.
     */
    public function isOpened(LeaveType $type, int $year): bool
    {
        return LeavePolicyVersion::query()->where('leave_type_id', $type->id)->where('effective_year', $year)->whereNotNull('used_at')->exists();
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
