<?php

declare(strict_types=1);

namespace App\Modules\Overview\Queries;

use App\Modules\Attendance\Contracts\RollCallStatus;
use App\Modules\Attendance\Contracts\RollCallTakers;
use App\Modules\Attendance\Contracts\SectionRollCall;
use App\Modules\Overview\Models\RollCallReminder;
use App\Modules\People\Models\Staff;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\Section;
use Carbon\CarbonImmutable;

/**
 * The principal's today in the current school (G1), as Overview's own plain arrays: the one Overview class that reads
 * today's roll calls and school days, through Part 1's contracts only (P38). Its controller and RemindRollCall name no
 * other module's contract.
 */
final readonly class TodayBoard
{
    public function __construct(private SchoolCalendar $calendar, private RollCallStatus $status, private RollCallTakers $takers) {}

    public function isSchoolDay(CarbonImmutable $date): bool
    {
        return $this->calendar->isSchoolDay($date);
    }

    /**
     * The morning marks of $date by status, and how many sections have no morning roll call. `left_early` is not a
     * morning status (Part 1 S44). All 0 on a day that is not a school day.
     *
     * @return array{present: int, absent: int, leave: int, sections_without_roll_call: int}
     */
    public function students(CarbonImmutable $date): array
    {
        return [...$this->status->studentCounts($date), 'sections_without_roll_call' => count($this->status->missingOn($date))];
    }

    /**
     * Every section's roll call on $date, in the classes' order: its taker, whether, when and by whom it was taken, and
     * when its taker (the one now, D51) was reminded that day.
     *
     * @return list<array{section_id: string, label: string, taker_staff_id: ?string, taker_name: ?string, taken: bool, taken_at: ?CarbonImmutable, taken_by_name: ?string, reminded_at: ?CarbonImmutable}>
     */
    public function rollCall(CarbonImmutable $date): array
    {
        $rows = $this->status->forDay($date);
        /** @var array<string, string> $labels section id => "V · A"; every row's section is one of this school's */
        $labels = Section::query()->with('schoolClass')->whereIn('id', array_map(fn (SectionRollCall $row): string => $row->sectionId, $rows))->get()
            ->mapWithKeys(fn (Section $section): array => [$section->id => $section->label()])->all();
        // Every taker and every one who took a roll call. whereIn needs no unique list, and a null (no taker, not taken)
        // matches no row, so none is filtered out.
        $staffIds = [
            ...array_map(fn (SectionRollCall $row): ?string => $row->takerStaffId, $rows),
            ...array_map(fn (SectionRollCall $row): ?string => $row->takenByStaffId, $rows),
        ];
        /** @var array<string, string> $names */
        $names = Staff::query()->whereIn('id', $staffIds)->pluck('name', 'id')->all();
        $reminded = $this->remindedOn($date);

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'section_id' => $row->sectionId,
                'label' => $labels[$row->sectionId],
                'taker_staff_id' => $row->takerStaffId,
                'taker_name' => $row->takerStaffId === null ? null : ($names[$row->takerStaffId] ?? null),
                'taken' => $row->taken,
                'taken_at' => $row->takenAt,
                'taken_by_name' => $row->takenByStaffId === null ? null : ($names[$row->takenByStaffId] ?? null),
                'reminded_at' => $row->takerStaffId === null ? null : ($reminded[$row->sectionId][$row->takerStaffId] ?? null),
            ];
        }

        return $out;
    }

    /**
     * The sections to remind on $date by $callerStaffId: no morning roll call yet, a taker who is not the caller, and
     * no reminder to that taker that day (a stand-in after the taker reminded went on leave is reminded too, owner
     * decision D51). The one definition of "remindable", for the today's `can_remind` and RemindRollCall.
     *
     * @return list<array{section_id: string, taker_staff_id: string}>
     */
    public function toRemind(CarbonImmutable $date, ?string $callerStaffId): array
    {
        $missing = $this->status->missingOn($date);
        $reminded = $this->remindedOn($date);
        $out = [];
        foreach ($missing as $sectionId) {
            $taker = $this->takers->takerOf($sectionId, $date);
            if ($taker !== null && $taker !== $callerStaffId && ! isset($reminded[$sectionId][$taker])) {
                $out[] = ['section_id' => $sectionId, 'taker_staff_id' => $taker];
            }
        }

        return $out;
    }

    /**
     * Who was reminded for each section on $date, and when (owner decision D51: a section reminded to its old taker is
     * not reminded for a stand-in).
     *
     * @return array<string, array<string, CarbonImmutable>> section id => taker staff id => when
     */
    private function remindedOn(CarbonImmutable $date): array
    {
        $out = [];
        foreach (RollCallReminder::query()->where('reminder_date', $date->toDateString())->get() as $reminder) {
            $out[$reminder->section_id][$reminder->taker_staff_id] = CarbonImmutable::instance($reminder->reminded_at);
        }

        return $out;
    }
}
