<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Saves the month the current school's leave year starts on the first of (T17), 1 to 12
 * (`leave.year_start.invalid` otherwise). Audited through SaveSetting. Needs leave.types.manage. L2 adds the refusal
 * once a year is opened.
 */
final readonly class SaveLeaveYearStart
{
    public function __construct(private CurrentSchool $current, private SaveSetting $save) {}

    public function handle(int $month): void
    {
        $this->current->require();
        AccessContext::require(LeavePermission::TYPES_MANAGE);

        if ($month < 1 || $month > 12) {
            throw new FieldError('year_start_month', 'leave.year_start.invalid');
        }

        $this->save->handle(LeavePolicies::START_MONTH, $month);
    }
}
