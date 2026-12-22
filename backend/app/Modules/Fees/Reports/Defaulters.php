<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Queries\Defaulters as DefaulterList;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\Fees\Support\ReminderRecipient;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * The defaulters list (design 8.1; C14): overdue only, as of today (Queries\Defaulters), each student with the
 * guardian a reminder would go to (ReminderRecipient: the marked primary, else the slots) and that guardian's phone,
 * and the last reminder's day and outcome. The phone is personal: it is shown only to whoever may see the fee reports
 * (fees.report.view, on screen and in the export) and is never in the params, the audit or a log. A charge with a
 * request waiting is listed, marked (ruling, carry 5). A student whose overdue holds a pay-by charge at full price while
 * its discount can still be earned has the offer beside it (PlanDiscountOffers::byStudent(); pilot plan F2.4, ruling
 * C-10).
 */
final class Defaulters extends FeeReport
{
    public const string KEY = FeeReports::DEFAULTERS;

    public function period(array $params): string
    {
        return (string) __('fees.reports.as_of', ['day' => FeeReports::dayText(app(SchoolClock::class)->today())]);
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.column.student'),
            Column::make('admission_no', 'fees.reports.column.admission_no'),
            Column::make('class', 'fees.reports.column.class'),
            Column::make('overdue', 'fees.reports.column.overdue'),
            Column::make('since', 'fees.reports.column.since'),
            Column::make('days', 'fees.reports.column.days'),
            Column::make('outstanding', 'fees.reports.column.outstanding'),
            Column::make('discount_offer', 'fees.reports.column.discount_offer'),
            Column::make('guardian', 'fees.reports.column.guardian'),
            Column::make('phone', 'fees.reports.column.phone'),
            Column::make('last_reminder', 'fees.reports.column.last_reminder'),
            Column::make('reminder_outcome', 'fees.reports.column.reminder_outcome'),
            Column::make('request_waiting', 'fees.reports.column.request_waiting'),
        ];
    }

    public function rows(array $params): iterable
    {
        $today = CarbonImmutable::parse(app(SchoolClock::class)->today()->toDateString());

        foreach (DefaulterList::on($today)->chunk(200) as $chunk) {
            $ids = array_values($chunk->map(fn (object $row): string => $row->student_id)->all());
            $guardians = ReminderRecipient::forStudents($ids);
            $offers = PlanDiscountOffers::byStudent($ids, $today);
            foreach ($chunk as $row) {
                $since = CarbonImmutable::parse($row->since);
                $guardian = $guardians[$row->student_id] ?? null;
                $outcome = $row->reminder_outcome === null ? null : ReminderOutcome::tryFrom($row->reminder_outcome);
                yield [
                    'name' => $row->name,
                    'admission_no' => $row->admission_no,
                    'class' => $row->class,
                    'overdue' => Money::chhetrum((int) $row->overdue),
                    'since' => FeeReports::dayText($since),
                    'days' => (int) $row->days,
                    'outstanding' => Money::chhetrum((int) $row->outstanding),
                    'discount_offer' => $offers[$row->student_id] ?? null,
                    'guardian' => $guardian?->name,
                    'phone' => $guardian?->phone,
                    'last_reminder' => $row->last_reminder === null ? null : FeeReports::dayText(CarbonImmutable::parse($row->last_reminder)),
                    'reminder_outcome' => $outcome?->label(),
                    'request_waiting' => $row->request_waiting,
                ];
            }
        }
    }
}
