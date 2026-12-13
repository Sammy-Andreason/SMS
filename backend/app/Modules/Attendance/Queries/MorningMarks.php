<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\SessionKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The counts of morning marks the reports and the monthly summaries are made of (S44, S201): a day is present,
 * absent or on leave by its morning mark; a present day is also left early when the student has a `left_early`
 * period mark that day. The current school's marks only (the model's school scope).
 */
final readonly class MorningMarks
{
    /** No day counted. */
    public const array NONE = ['present' => 0, 'absent' => 0, 'leave' => 0, 'left_early' => 0];

    /**
     * Each enrolment's counts per month (Y-m) over every morning mark of the months given, whatever the calendar or
     * the placements say: what the monthly summaries hold (S200). Null enrolment ids means every enrolment, null
     * dates every day.
     *
     * @param  list<string>|null  $enrolmentIds
     * @return array<string, array<string, array{present: int, absent: int, leave: int, left_early: int}>> enrolment id => month => counts
     */
    public function byMonth(?array $enrolmentIds, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $rows = $this->marks($enrolmentIds, $from, $to)
            ->selectRaw("attendance_marks.enrolment_id, to_char(attendance_sessions.attendance_date, 'YYYY-MM') as month")
            ->selectRaw(self::COUNTS, self::bindings())
            ->groupByRaw('1, 2')
            ->toBase()
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[self::text($row->enrolment_id)][self::text($row->month)] = self::counts($row);
        }

        return $out;
    }

    /**
     * Each enrolment's counts over the marks from $spanFrom to $spanTo, split in two: `counted`, the marks a report
     * of $from to $to counts (the day inside the period, a school day by $schoolDays, the enrolment placed in the
     * session's section that day, and the section $sectionId when given), and `excluded`, every other mark of the
     * span. A report of the marks reads `counted`; one of the summaries takes `excluded` off them (S200).
     *
     * @param  list<string>  $enrolmentIds
     * @param  list<string>  $schoolDays  Y-m-d
     * @return array<string, array{counted: array{present: int, absent: int, leave: int, left_early: int}, excluded: array{present: int, absent: int, leave: int, left_early: int}}>
     */
    public function split(array $enrolmentIds, CarbonImmutable $spanFrom, CarbonImmutable $spanTo, CarbonImmutable $from, CarbonImmutable $to, array $schoolDays, ?string $sectionId): array
    {
        if ($enrolmentIds === []) {
            return [];
        }

        $counted = 'attendance_sessions.attendance_date between ?::date and ?::date'
            .' and attendance_sessions.attendance_date = any(?::date[])'
            .($sectionId === null ? '' : ' and attendance_sessions.section_id = ?::uuid')
            .' and exists (select 1 from enrolment_placements p where p.enrolment_id = attendance_marks.enrolment_id'
            .' and p.section_id = attendance_sessions.section_id and p.starts_on <= attendance_sessions.attendance_date'
            .' and (p.ends_on is null or p.ends_on >= attendance_sessions.attendance_date))';
        $bindings = [$from->toDateString(), $to->toDateString(), '{'.implode(',', $schoolDays).'}', ...($sectionId === null ? [] : [$sectionId])];

        $inner = $this->marks($enrolmentIds, $spanFrom, $spanTo)
            ->selectRaw('attendance_marks.enrolment_id, attendance_marks.status')
            ->selectRaw("({$counted}) as counted", $bindings)
            ->selectRaw(self::LEFT_EARLY.' as left_early', [SessionKind::Period->value, MarkStatus::LeftEarly->value])
            ->toBase();

        $rows = DB::query()->fromSub($inner, 'k')
            ->selectRaw('k.enrolment_id')
            ->selectRaw(self::SPLIT, self::splitBindings())
            ->groupBy('k.enrolment_id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[self::text($row->enrolment_id)] = [
                'counted' => self::counts($row, 'c_'),
                'excluded' => self::counts($row, 'x_'),
            ];
        }

        return $out;
    }

    /** Whether the student left early (a `left_early` period mark) on the morning session's day. */
    private const string LEFT_EARLY = '(exists (select 1 from attendance_marks pm join attendance_sessions ps on ps.id = pm.session_id'
        .' where ps.kind = ? and ps.attendance_date = attendance_sessions.attendance_date'
        .' and pm.enrolment_id = attendance_marks.enrolment_id and pm.status = ?))';

    /** The four counts over the marks of a group. */
    private const string COUNTS = 'count(*) filter (where attendance_marks.status = ?) as present,'
        .' count(*) filter (where attendance_marks.status = ?) as absent,'
        .' count(*) filter (where attendance_marks.status = ?) as leave,'
        .' count(*) filter (where attendance_marks.status = ? and '.self::LEFT_EARLY.') as left_early';

    /** The counts of the split, `c_` counted and `x_` excluded. */
    private const string SPLIT = 'count(*) filter (where k.counted and k.status = ?) as c_present,'
        .' count(*) filter (where k.counted and k.status = ?) as c_absent,'
        .' count(*) filter (where k.counted and k.status = ?) as c_leave,'
        .' count(*) filter (where k.counted and k.status = ? and k.left_early) as c_left_early,'
        .' count(*) filter (where not k.counted and k.status = ?) as x_present,'
        .' count(*) filter (where not k.counted and k.status = ?) as x_absent,'
        .' count(*) filter (where not k.counted and k.status = ?) as x_leave,'
        .' count(*) filter (where not k.counted and k.status = ? and k.left_early) as x_left_early';

    /**
     * The morning marks (joined to their sessions) of the enrolments given (null: all) from $from to $to (null: all).
     *
     * @param  list<string>|null  $enrolmentIds
     * @return Builder<AttendanceMark>
     */
    private function marks(?array $enrolmentIds, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        return AttendanceMark::query()
            ->join('attendance_sessions', 'attendance_sessions.id', '=', 'attendance_marks.session_id')
            ->where('attendance_sessions.kind', SessionKind::Morning)
            ->when($from !== null && $to !== null, fn (Builder $marks): Builder => $marks->whereBetween('attendance_sessions.attendance_date', [$from?->toDateString(), $to?->toDateString()]))
            ->when($enrolmentIds !== null, fn (Builder $marks): Builder => $marks->whereIn('attendance_marks.enrolment_id', $enrolmentIds ?? []));
    }

    /** @return list<string> COUNTS' bindings */
    private static function bindings(): array
    {
        return [
            MarkStatus::Present->value, MarkStatus::Absent->value, MarkStatus::Leave->value,
            MarkStatus::Present->value, SessionKind::Period->value, MarkStatus::LeftEarly->value,
        ];
    }

    /** @return list<string> */
    private static function splitBindings(): array
    {
        $statuses = [MarkStatus::Present->value, MarkStatus::Absent->value, MarkStatus::Leave->value, MarkStatus::Present->value];

        return [...$statuses, ...$statuses];
    }

    /** @return array{present: int, absent: int, leave: int, left_early: int} */
    private static function counts(object $row, string $prefix = ''): array
    {
        $int = fn (string $column): int => is_numeric($row->{$prefix.$column} ?? null) ? (int) $row->{$prefix.$column} : 0;

        return ['present' => $int('present'), 'absent' => $int('absent'), 'leave' => $int('leave'), 'left_early' => $int('left_early')];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
