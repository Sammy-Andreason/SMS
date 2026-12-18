<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\LeaveStatus;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\School\Models\Section;
use Carbon\CarbonImmutable;

/**
 * The waiting child leave a staff member may answer (review Minor 4, T223): those whose section they take on the
 * request's first day, the one rule AnswerChildLeave checks and AskChildLeave tells by. So the queue shows a request to
 * exactly the one who may answer it, even when they stand in for its first day but not today, or the other way round.
 * One roll-call taker question per section and first day among the waiting requests.
 */
final readonly class ChildLeaveQueue
{
    public function __construct(private RollCallTaker $rollCall) {}

    /** @return list<string> the ids of the waiting requests $staffId may answer */
    public function waitingFor(string $staffId): array
    {
        $waiting = ChildLeaveRequest::query()->where('status', LeaveStatus::Waiting)->get(['id', 'section_id', 'first_day']);
        $sections = Section::query()->whereKey($waiting->pluck('section_id')->unique()->values()->all())->get()->keyBy('id');

        // By section id, then first day: nested, not a joined key, and array_key_exists so a day with no taker is not
        // asked again (Stage 2 Part 2 landing, T228).
        /** @var array<string, array<string, string|null>> $takers */
        $takers = [];
        $ids = [];
        foreach ($waiting as $request) {
            $day = $request->first_day->toDateString();
            if (! array_key_exists($day, $takers[$request->section_id] ?? [])) {
                $section = $sections->get($request->section_id);
                $takers[$request->section_id][$day] = $section === null ? null : $this->rollCall->forSection($section, CarbonImmutable::instance($request->first_day));
            }
            if ($takers[$request->section_id][$day] === $staffId) {
                $ids[] = $request->id;
            }
        }

        return $ids;
    }
}
