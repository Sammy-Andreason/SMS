<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * Saves the month the current school's leave year starts on the first of (T17), 1 to 12
 * (`leave.year_start.invalid` otherwise). Refused once any leave year was opened (`leave.year_start.opened`, T17).
 * When the new month puts today in another leave year, every policy version moves by the same number of years, so a
 * version set for "this leave year" (the starting types', seeded before the month was chosen) is still in force this
 * leave year, and one set for the next is still the next's (review I1, ruling T176). Audited through SaveSetting and
 * on each version moved. Needs leave.types.manage.
 */
final readonly class SaveLeaveYearStart
{
    public function __construct(
        private CurrentSchool $current,
        private SaveSetting $save,
        private LeavePolicies $policies,
        private SchoolClock $clock,
    ) {}

    public function handle(int $month): void
    {
        $this->current->require();
        AccessContext::require(LeavePermission::TYPES_MANAGE);

        Transactions::run(function () use ($month): void {
            // Alone with the start (LeavePolicies::lockStartMonth): an opening in flight is waited for and then seen,
            // and an opening after this one reads the new month (L2 review m2).
            $was = $this->policies->lockStartMonth();

            // Every opening was made on the leave year as it then started; moving the start would split or overlap them.
            if ($this->policies->everOpened()) {
                throw new FieldError('month', 'leave.year_start.opened');
            }

            if ($month < 1 || $month > 12) {
                throw new FieldError('year_start_month', 'leave.year_start.invalid');
            }

            $this->save->handle(LeavePolicies::START_MONTH, $month);

            $today = $this->clock->today();
            self::moveVersions(LeaveYear::containing($today, $month) - LeaveYear::containing($today, $was));
        });
    }

    /**
     * Moves every policy version $years leave years (-1, 0 or 1). Nothing is opened yet, so none is used. Each type's
     * versions move from the end they are moving towards, so two of one type never meet on one year.
     */
    private static function moveVersions(int $years): void
    {
        if ($years === 0) {
            return;
        }

        // $years is never 0 here, so `>= 0` or `> -1` would say the same: those mutants are ignored.
        $forward = $years > 0; // @pest-mutate-ignore: GreaterToGreaterOrEqual,DecrementInteger
        $versions = LeavePolicyVersion::query()->orderBy('effective_year', $forward ? 'desc' : 'asc')->orderBy('id')->lockForUpdate()->get();
        foreach ($versions as $version) {
            $version->effective_year += $years;
            $version->save();
        }
    }
}
