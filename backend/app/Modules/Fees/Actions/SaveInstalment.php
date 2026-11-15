<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\CalendarUse;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Moves one fee calendar row's issue and due dates (design 3.3; D3), while no charge uses that row: so the January
 * and February rows of the monthly plan stay movable until each is issued, long after the year's first charge. The
 * issue date may come before the row's months (months billed ahead), never after them; the months it covers never
 * change.
 *
 * Refused: an issue date after the row's last month (`issue_on`, `fees.calendar.issue_after_months`, ruling M2; a
 * CHECK is the backstop); a due date before the issue date (`due_on`, `fees.calendar.due_before_issue`); a row a charge uses
 * (`form`, `fees.calendar.row_used`; CalendarUse, from C5b, whose freeze trigger is the backstop). The row is held
 * FOR UPDATE while it is checked. Needs fees.setup.manage. Auditable writes `fees.instalment.updated`.
 */
final readonly class SaveInstalment
{
    public function __construct(private CurrentSchool $current, private CalendarUse $use) {}

    public function handle(FeePlanInstalment $row, CarbonImmutable $issueOn, CarbonImmutable $dueOn): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        if ($dueOn->lessThan($issueOn)) {
            throw new FieldError('due_on', 'fees.calendar.due_before_issue');
        }

        Transactions::run(function () use ($row, $issueOn, $dueOn): void {
            $locked = FeePlanInstalment::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->id, $this->use->usedRowIds($locked->academicYear), true)) {
                throw new FieldError('form', 'fees.calendar.row_used');
            }
            if ($issueOn->greaterThan($locked->covers_to)) {
                throw new FieldError('issue_on', 'fees.calendar.issue_after_months');
            }

            $locked->fill(['issue_on' => $issueOn->toDateString(), 'due_on' => $dueOn->toDateString()])->save();
        });

        $row->refresh();
    }
}
