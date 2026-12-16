<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Saves the month the current school's leave year starts on the first of (T17), 1 to 12
 * (`leave.year_start.invalid` otherwise). Refused once any leave year was opened (`leave.year_start.opened`, T17).
 * Audited through SaveSetting. Needs leave.types.manage.
 */
final readonly class SaveLeaveYearStart
{
    public function __construct(private CurrentSchool $current, private SaveSetting $save) {}

    public function handle(int $month): void
    {
        $this->current->require();
        AccessContext::require(LeavePermission::TYPES_MANAGE);

        // Every opening was made on the leave year as it then started; moving the start would split or overlap them.
        if (LeaveYearOpening::query()->exists()) {
            throw new FieldError('month', 'leave.year_start.opened');
        }

        if ($month < 1 || $month > 12) {
            throw new FieldError('year_start_month', 'leave.year_start.invalid');
        }

        $this->save->handle(LeavePolicies::START_MONTH, $month);
    }
}
