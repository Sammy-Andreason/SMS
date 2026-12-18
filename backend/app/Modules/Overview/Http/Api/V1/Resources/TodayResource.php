<?php

declare(strict_types=1);

namespace App\Modules\Overview\Http\Api\V1\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The principal's today for the app (G1, G2), not wrapped in `data`.
 *
 * @property array{date: CarbonImmutable, school_day: bool, students: array{present: int, absent: int, leave: int, sections_without_roll_call: int}, roll_call: list<array{section_id: string, label: string, taker_staff_id: ?string, taker_name: ?string, taken: bool, taken_at: ?CarbonImmutable, taken_by_name: ?string, reminded_at: ?CarbonImmutable}>, can_remind: bool, staff: null|array{present: list<array{staff_id: string, name: string, position: ?string, checked_in_at: ?CarbonImmutable, marked_by_office: bool}>, on_leave: list<array{staff_id: string, name: string, position: ?string, leave_type: ?string, until: ?CarbonImmutable}>, not_marked: list<array{staff_id: string, name: string, position: ?string}>, absent: list<array{staff_id: string, name: string, position: ?string, marked_by_office: bool}>}, approvals_waiting: int, links: array{attendance_reports: string, approvals: string}} $resource
 */
final class TodayResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $today = $this->resource;

        return [
            /** Today in the school, Y-m-d. */
            'date' => $today['date']->toDateString(),
            /** Whether today is a school day. */
            'school_day' => $today['school_day'],
            /** Today's morning marks by status, and how many sections have no roll call yet. */
            'students' => $today['students'],
            /** Every section's roll call today, in the classes' order; empty on a day that is not a school day. */
            'roll_call' => array_map(fn (array $row): array => [
                'section_id' => $row['section_id'],
                /** "V · A". */
                'label' => $row['label'],
                /** Who takes it today; null when nobody can. */
                'taker_staff_id' => $row['taker_staff_id'],
                'taker_name' => $row['taker_name'],
                'taken' => $row['taken'],
                'taken_at' => $row['taken_at']?->toIso8601String(),
                'taken_by_name' => $row['taken_by_name'],
                /** When its taker was reminded today, if they were. */
                'reminded_at' => $row['reminded_at']?->toIso8601String(),
            ], $today['roll_call']),
            /** Whether "remind" would tell anyone: a section with no roll call, not reminded today, whose taker is not the caller. */
            'can_remind' => $today['can_remind'],
            /**
             * Today's staff, each list by name; nobody is "not marked" on a day that is not a school day. Null unless
             * the caller may also see staff attendance.
             */
            'staff' => $today['staff'] === null ? null : [
                /** Checked in (the time, UTC) or marked present by the office (`checked_in_at` null). */
                'present' => array_map(fn (array $row): array => [...$row, 'checked_in_at' => $row['checked_in_at']?->toIso8601String()], $today['staff']['present']),
                /** On approved leave (its type and last day, Y-m-d), or marked on leave by the office (both null). */
                'on_leave' => array_map(fn (array $row): array => [...$row, 'until' => $row['until']?->toDateString()], $today['staff']['on_leave']),
                /** Not checked in and not marked yet. */
                'not_marked' => $today['staff']['not_marked'],
                /** Marked absent by the office. */
                'absent' => $today['staff']['absent'],
            ],
            /** How many documents wait for the caller's decision: the waiting staff leave and every other approvals queue. */
            'approvals_waiting' => $today['approvals_waiting'],
            /** The web pages of the attendance reports and the approvals inbox. */
            'links' => $today['links'],
        ];
    }
}
