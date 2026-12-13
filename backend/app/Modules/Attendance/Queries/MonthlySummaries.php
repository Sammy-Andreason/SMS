<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\Models\MonthlySummary;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The monthly summaries' reads and writes (S200): each (enrolment, month) row is recounted from the marks
 * (MorningMarks::byMonth) and replaced whole, so a recount after any change, an incremental one from ApplyMark or a
 * rebuild, gives the same row. A key with no marks left has no row. Writers hold the attendance counter's lock.
 */
final readonly class MonthlySummaries
{
    /** Rows inserted per statement. */
    private const int CHUNK = 500;

    public function __construct(private MorningMarks $marks, private CurrentSchool $current) {}

    /**
     * Recounts the rows of the keys given (month as Y-m, or any date of the month).
     *
     * @param  list<array{enrolment_id: string, month: string}>  $keys
     */
    public function refresh(array $keys): void
    {
        Transactions::requireTransaction('MonthlySummaries::refresh()');

        $byMonth = [];
        foreach ($keys as $key) {
            $byMonth[substr($key['month'], 0, 7)][$key['enrolment_id']] = true;
        }

        foreach ($byMonth as $month => $enrolments) {
            $ids = array_keys($enrolments);
            $first = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01') ?: throw new InvalidArgumentException("Not a month: [{$month}].");

            MonthlySummary::query()->whereIn('enrolment_id', $ids)->where('month', $first->toDateString())->delete();
            $this->insert($this->marks->byMonth($ids, $first, $first->endOfMonth()));
        }
    }

    /** Recounts every row of the current school. */
    public function rebuild(): void
    {
        Transactions::requireTransaction('MonthlySummaries::rebuild()');

        MonthlySummary::query()->delete();
        $this->insert($this->marks->byMonth(null));
    }

    /**
     * The summed rows of the enrolments given, of the months from $from's to $to's.
     *
     * @param  list<string>  $enrolmentIds
     * @return array<string, array{present: int, absent: int, leave: int, left_early: int}> enrolment id => counts
     */
    public function sums(array $enrolmentIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($enrolmentIds === []) {
            return [];
        }

        $rows = MonthlySummary::query()
            ->whereIn('enrolment_id', $enrolmentIds)
            ->whereBetween('month', [$from->startOfMonth()->toDateString(), $to->startOfMonth()->toDateString()])
            ->groupBy('enrolment_id')
            ->selectRaw('enrolment_id, sum(days_present) as present, sum(days_absent) as absent, sum(days_leave) as leave, sum(days_left_early) as left_early')
            ->toBase()
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $int = fn (string $column): int => is_numeric($row->{$column} ?? null) ? (int) $row->{$column} : 0;
            $out[is_string($row->enrolment_id) ? $row->enrolment_id : ''] = [
                'present' => $int('present'), 'absent' => $int('absent'), 'leave' => $int('leave'), 'left_early' => $int('left_early'),
            ];
        }

        return $out;
    }

    /** @param  array<string, array<string, array{present: int, absent: int, leave: int, left_early: int}>>  $counts */
    private function insert(array $counts): void
    {
        $school = $this->current->require()->id;
        $now = now();
        $rows = [];

        foreach ($counts as $enrolmentId => $months) {
            foreach ($months as $month => $count) {
                $rows[] = [
                    'id' => (string) Str::uuid7(), 'school_id' => $school, 'enrolment_id' => $enrolmentId, 'month' => $month.'-01',
                    'days_present' => $count['present'], 'days_absent' => $count['absent'], 'days_leave' => $count['leave'],
                    'days_left_early' => $count['left_early'], 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            MonthlySummary::query()->insert($chunk);
        }
    }
}
