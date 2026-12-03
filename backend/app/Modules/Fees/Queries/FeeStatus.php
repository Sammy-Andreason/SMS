<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeeStatusLevel;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Fee status (design 7.1; C12): who has paid, what is due and what is overdue, school → class → section → student,
 * for one academic year. Each level is one grouped statement (carry 9: no read per student): the year's enrolments
 * that are not void (left ones too: what they owe is still owed), each with its section (its latest placement), its
 * plan in force, its charges' figures (FeeStatusRow) and its student's advance, filtered, then summed by class, by
 * section or by student. The level's total is the sum of its rows.
 *
 * Every charge belongs to its enrolment, so to its year, class and section. Advance belongs to a student, not to a
 * year: it is shown on the student's enrolment of the year read. The figures are the year's (ruling, review I4): for
 * the whole school with no status or plan filter, a reconciliation under the total gives other years' outstanding and
 * the advance of students not enrolled that year beside the books' totals, so the year and the rest are the books.
 * Overdue is ChargeStatus's rule in SQL: owed above nothing on a charge whose due day plus the grace days
 * (`fees.grace_days`, D4) is before today (Outstanding::overdue(), shared with the reminders).
 */
final class FeeStatus
{
    public static function level(FeeStatusFilter $filter): FeeStatusLevel
    {
        return match (true) {
            $filter->sectionId !== null => FeeStatusLevel::Section,
            $filter->classId !== null => FeeStatusLevel::SchoolClass,
            default => FeeStatusLevel::School,
        };
    }

    public static function table(FeeStatusFilter $filter): FeeStatusTable
    {
        $level = self::level($filter);
        $rows = [];
        foreach (self::grouped($filter, $level)->get() as $row) {
            /** @var object{id: string, label: string, students: int|string, charged: int|string, concessions: int|string, written_off: int|string, paid: int|string, outstanding: int|string, overdue: int|string, advance: int|string, usable: int|string} $row */
            $rows[] = new FeeStatusRow((string) $row->id, $row->label, (int) $row->students,
                self::money($row->charged), self::money($row->concessions), self::money($row->written_off), self::money($row->paid),
                self::money($row->outstanding), self::money($row->overdue), self::money($row->advance), self::money($row->usable));
        }

        $total = FeeStatusRow::none('', (string) __('fees.status.total'));
        foreach ($rows as $row) {
            $total = $total->plus($row);
        }

        return new FeeStatusTable($level, $rows, $total, $filter->isWholeSchool() ? self::reconcile($total) : null);
    }

    /**
     * The year's total beside everything Fees holds and the books (review I4): what is owed on all charges and held by
     * all students (one read each), the rest being other years' and those not enrolled that year, and the books'
     * totals of the two control accounts.
     */
    private static function reconcile(FeeStatusRow $total): FeeStatusReconciliation
    {
        $owedAll = Money::sum(Outstanding::perStudent());
        $advanceAll = Money::sum(Outstanding::advancePerStudent(RefundStatus::booked()));
        $books = app(PartyBalances::class);

        return new FeeStatusReconciliation(
            $total->outstanding, $owedAll->minusAllowingNegative($total->outstanding), Money::sum($books->balances(ChargeIssued::RECEIVABLE, PartyKind::Student)),
            $total->advance, $advanceAll->minusAllowingNegative($total->advance), Money::sum($books->balances(PaymentRecorded::ADVANCE, PartyKind::Student)),
        );
    }

    /** The level's one statement: the year's enrolments, filtered, summed by class, section or student. */
    private static function grouped(FeeStatusFilter $filter, FeeStatusLevel $level): QueryBuilder
    {
        $figures = 'count(*) as students, sum(s.charged)::bigint as charged, sum(s.concessions)::bigint as concessions, sum(s.written_off)::bigint as written_off, sum(s.paid)::bigint as paid, sum(s.outstanding)::bigint as outstanding, sum(s.overdue)::bigint as overdue, sum(s.advance)::bigint as advance, sum(s.usable)::bigint as usable';
        $query = DB::query()->fromSub(self::enrolments($filter), 's');

        return match ($level) {
            FeeStatusLevel::Section => $query->where('s.section_id', $filter->sectionId)
                ->join('students', 'students.id', '=', 's.student_id')
                ->groupBy('s.student_id', 'students.first_name', 'students.last_name')
                ->selectRaw("s.student_id::text as id, students.first_name || ' ' || students.last_name as label, {$figures}")
                ->orderBy('students.first_name')->orderBy('students.last_name')->orderBy('s.student_id'),
            FeeStatusLevel::SchoolClass => $query->where('s.class_id', $filter->classId)
                ->join('sections', 'sections.id', '=', 's.section_id')->join('classes', 'classes.id', '=', 'sections.class_id')
                ->groupBy('s.section_id', 'sections.name', 'classes.name')
                ->selectRaw("s.section_id::text as id, classes.name || ' · ' || sections.name as label, {$figures}")
                ->orderBy('sections.name')->orderBy('s.section_id'),
            FeeStatusLevel::School => $query->join('classes', 'classes.id', '=', 's.class_id')
                ->groupBy('s.class_id', 'classes.name', 'classes.position')
                ->selectRaw("s.class_id::text as id, classes.name as label, {$figures}")
                ->orderBy('classes.position')->orderBy('classes.name')->orderBy('s.class_id'),
        };
    }

    /**
     * The year's enrolments that are not void, one row each: class, section, student, plan in force, the figures of
     * its charges and its student's advance (both figures, one read: Outstanding::advanceFiguresByStudent()); with the
     * filters but the level's own key applied.
     */
    private static function enrolments(FeeStatusFilter $filter): QueryBuilder
    {
        $today = app(SchoolClock::class)->today();
        $year = $filter->year();
        $month = ($year->ends_on->lessThan($today) ? CarbonImmutable::parse($year->ends_on->toDateString()) : $today)->startOfMonth()->toDateString();

        $plans = 'select fp.plan from fee_enrolment_plans fp join fee_enrolments fe on fe.id = fp.fee_enrolment_id where fe.enrolment_id = enrolments.id';
        $base = Enrolment::query()->where('enrolments.academic_year_id', $filter->yearId)->where('enrolments.status', '!=', EnrolmentStatus::Void)
            ->leftJoinSub(self::perEnrolment($filter->yearId, $today, app(Settings::class)->int('fees.grace_days')), 'c', 'c.enrolment_id', '=', 'enrolments.id')
            ->leftJoinSub(Outstanding::advanceFiguresByStudent(), 'b', 'b.student_id', '=', 'enrolments.student_id')
            ->selectRaw('enrolments.class_id, enrolments.student_id, (select p.section_id from enrolment_placements p where p.enrolment_id = enrolments.id order by p.starts_on desc, p.id desc limit 1) as section_id')
            ->selectRaw("coalesce(({$plans} and fp.effective_from <= ? order by fp.effective_from desc limit 1), ({$plans} order by fp.effective_from limit 1), ?) as plan", [$month, app(Settings::class)->string('fees.default_plan')])
            ->selectRaw('coalesce(c.charged, 0) as charged, coalesce(c.concessions, 0) as concessions, coalesce(c.written_off, 0) as written_off, coalesce(c.paid, 0) as paid, coalesce(c.outstanding, 0) as outstanding, coalesce(c.overdue, 0) as overdue, coalesce(b.booked, 0) as advance, coalesce(b.usable, 0) as usable');

        $outer = DB::query()->fromSub($base, 'e');
        if ($filter->classId !== null && $filter->sectionId === null) {
            $outer->where('class_id', $filter->classId);
        }
        if ($filter->plan !== null && FeePlan::tryFrom($filter->plan) !== null) {
            $outer->where('plan', $filter->plan);
        }

        return match ($filter->status) {
            'nothing_owed' => $outer->where('outstanding', '=', 0),
            'due' => $outer->where('outstanding', '>', 0)->where('overdue', '=', 0),
            'overdue' => $outer->where('overdue', '>', 0),
            default => $outer,
        };
    }

    /**
     * The year's charges summed by enrolment, from Outstanding::chargeFigures() (the one in-force and owed statement):
     * charged (less cancellations in force), concessions, write-offs and paid in force, outstanding, and overdue (owed
     * on a charge past its due day plus $grace days: ChargeStatus's rule, pinned against it in FeeStatusTest).
     */
    private static function perEnrolment(string $yearId, CarbonImmutable $today, int $grace): QueryBuilder
    {
        $charges = FeeCharge::query()->select('fee_charges.id')->whereIn('fee_charges.enrolment_id', Enrolment::query()->select('id')->where('academic_year_id', $yearId));
        $overdue = Outstanding::overdue('f', $grace, $today);

        return DB::query()->fromSub(Outstanding::chargeFigures($charges)->addSelect('fee_charges.enrolment_id', 'fee_charges.amount', 'fee_charges.due_on'), 'f')
            ->selectRaw('f.enrolment_id, sum(f.amount - f.cancelled) as charged, sum(f.conceded) as concessions, sum(f.written_off) as written_off, sum(f.allocated) as paid, sum(f.owed) as outstanding')
            ->selectRaw('sum(case when f.owed > 0 and '.$overdue[0].' then f.owed else 0 end) as overdue', $overdue[1])
            ->groupBy('f.enrolment_id');
    }

    private static function money(int|string $chhetrum): Money
    {
        return Money::chhetrum((int) $chhetrum);
    }
}
