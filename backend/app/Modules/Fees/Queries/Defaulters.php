<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\People\EnrolmentStatus;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * The defaulters (design 8.1, C14): every student with something overdue now, by fee status's rule (owed above
 * nothing on a charge whose due day plus the grace days is before today: Outstanding::overdue(), `fees.grace_days`;
 * carry 4), most overdue first, each with what is overdue, since when (the oldest overdue due day), all they owe, the
 * class of their latest enrolment that is not void (phase C review M5), and their last reminder (`fee_reminders`,
 * latest by day: its day and outcome).
 *
 * Ruling (carry 5): a charge with a cancellation or write-off request waiting is shown, as fee status shows it (the
 * request is not decided, and the books still hold the charge), with `request_waiting` set, unlike the reminders,
 * which leave it out of the arrears they send for. Read lazily, a page at a time.
 */
final class Defaulters
{
    /**
     * @return LazyCollection<int, object{student_id: string, name: string, admission_no: string, class: string|null, overdue: int, since: string, days: int, outstanding: int, request_waiting: bool, last_reminder: string|null, reminder_outcome: string|null}>
     */
    public static function on(CarbonImmutable $today): LazyCollection
    {
        $grace = app(Settings::class)->int('fees.grace_days');
        [$overdue, $bindings] = Outstanding::overdue('fee_charges', $grace, $today);
        // Each charge marked late once (simplify #10): owed and overdue by the shared rule, with its days past the due
        // day plus grace.
        $charges = Outstanding::owed()->addSelect('fee_charges.id', 'fee_charges.student_id', 'fee_charges.due_on')
            ->selectRaw("{$overdue} as overdue_now, ?::date - (fee_charges.due_on + ?::int) as days_past", [...$bindings, $today->toDateString(), $grace]);

        $students = DB::query()->fromSub($charges, 'o')
            ->where('o.owed', '>', 0)
            ->groupBy('o.student_id')
            ->selectRaw('o.student_id, sum(o.owed) filter (where o.overdue_now)::bigint as overdue, min(o.due_on) filter (where o.overdue_now)::text as since, max(o.days_past) filter (where o.overdue_now)::int as days, sum(o.owed)::bigint as outstanding')
            ->selectRaw('bool_or(o.overdue_now and exists (select 1 from fee_adjustment_requests q where q.fee_charge_id = o.id and q.status = ?)) as request_waiting', [AdjustmentRequestStatus::Submitted->value])
            ->havingRaw('bool_or(o.overdue_now)');

        $class = DB::table('enrolments as e')->join('classes as k', 'k.id', '=', 'e.class_id')->join('academic_years as y', 'y.id', '=', 'e.academic_year_id')
            ->whereColumn('e.student_id', 'd.student_id')->where('e.status', '<>', EnrolmentStatus::Void->value)
            ->orderByDesc('y.starts_on')->orderByDesc('e.id')->limit(1);

        /** @var LazyCollection<int, object{student_id: string, name: string, admission_no: string, class: string|null, overdue: int, since: string, days: int, outstanding: int, request_waiting: bool, last_reminder: string|null, reminder_outcome: string|null}> */
        return DB::query()->fromSub($students, 'd')->join('students as s', 's.id', '=', 'd.student_id')
            ->selectRaw("d.student_id::text as student_id, s.first_name || ' ' || s.last_name as name, s.admission_no, d.overdue, d.since, d.days, d.outstanding, d.request_waiting")
            ->selectSub($class->select('k.name'), 'class')
            ->selectSub(self::lastReminder()->selectRaw('r.reminder_date::text'), 'last_reminder')
            ->selectSub(self::lastReminder()->select('r.outcome'), 'reminder_outcome')
            ->orderByDesc('d.overdue')->orderBy('d.student_id')
            ->lazy(200);
    }

    /** The student's (`d.student_id`) latest reminder, by day: the caller selects what of it. */
    private static function lastReminder(): QueryBuilder
    {
        return DB::table('fee_reminders as r')->whereColumn('r.student_id', 'd.student_id')->orderByDesc('r.reminder_date')->orderByDesc('r.id')->limit(1);
    }
}
