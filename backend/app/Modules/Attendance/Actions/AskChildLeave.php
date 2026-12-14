<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Actions;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\LeaveReason;
use App\Modules\Attendance\LeaveStatus;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\ChildGuardians;
use App\Modules\Attendance\Queries\RollCallTaker;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * A parent asks leave for their child (S34; the prototype's family_store askChildLeave). Online only, one
 * transaction that first locks the child's row, so two asks for one child never both pass the overlap check:
 *
 * - The caller is a current guardian of the child (ChildGuardians), else 404.
 * - An `id` already stored here is that request, answered as it is (a create with a client id, ARCH 7), before any
 *   rule, so a retry the next day is not "in the past"; an id naming another child's request, or held by another
 *   school, is 409 resource.id_conflict.
 * - The first day is today or later; the last day at most 90 days after today (the days as sent); both ends are
 *   then trimmed to school days (SchoolCalendar), and at least one must be left; school_days counts them as the
 *   calendar stands now (S192). Other needs a note (trimmed). The days may not overlap a waiting or accepted request
 *   of the child (409, naming that request's days).
 * - The section is the one the child is placed in on the first day; its roll-call taker that day is told.
 */
final readonly class AskChildLeave
{
    /** How many days after today the last day may be. */
    public const int DAYS_AHEAD = 90;

    /** The longest note. */
    public const int NOTE_MAX = 500;

    public function __construct(
        private ChildGuardians $guardians,
        private SchoolCalendar $calendar,
        private SchoolClock $clock,
        private RollCallTaker $rollCall,
        private Audiences $audiences,
        private Notifier $notifier,
    ) {}

    /**
     * @param  array<array-key, mixed>  $input  `id` (optional), `first_day`, `last_day`, `reason`, `note`
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 resource.id_conflict
     * @throws Problem 409 child_leave.overlaps
     * @throws Problem 422 child_leave.start_in_past
     * @throws Problem 422 child_leave.too_far_ahead
     * @throws Problem 422 child_leave.no_school_day
     * @throws Problem 422 child_leave.note_required
     */
    public function handle(Student $student, array $input): ChildLeaveRequest
    {
        $access = AccessContext::require(AttendancePermission::CHILD_LEAVE_REQUEST);
        $guardianId = $this->guardians->require($access, $student);

        $valid = Validator::make($input, [
            'id' => ['nullable', 'uuid:7'],
            'first_day' => ['required', 'date_format:Y-m-d'],
            'last_day' => ['required', 'date_format:Y-m-d', 'after_or_equal:first_day'],
            'reason' => ['required', Rule::enum(LeaveReason::class)],
            'note' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
        ])->validate();
        $id = is_string($valid['id'] ?? null) ? strtolower($valid['id']) : null;
        $asked = [
            'first' => self::date($valid['first_day']),
            'last' => self::date($valid['last_day']),
            'reason' => LeaveReason::from(self::text($valid['reason'])),
            'note' => trim(self::text($valid['note'] ?? '')),
        ];

        try {
            return DB::transaction(function () use ($student, $asked, $id, $guardianId): ChildLeaveRequest {
                Student::query()->whereKey($student->id)->lockForUpdate()->first();

                if ($id !== null && ($existing = ChildLeaveRequest::query()->find($id)) !== null) {
                    return $existing->student_id === $student->id ? $existing : throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
                }

                $request = $this->make($student, $asked, $guardianId);
                if ($id !== null) {
                    $request->id = $id;
                }
                $request->save();
                $this->tell($request, $student, $guardianId);

                return $request;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Only an id another school holds reaches here: this school's would have been found under the lock.
            if ($e->index === 'child_leave_requests_pkey') {
                throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
            }

            throw $e;
        }
    }

    /**
     * The new request, unsaved, after the rules.
     *
     * @param  array{first: CarbonImmutable, last: CarbonImmutable, reason: LeaveReason, note: string}  $asked  the note trimmed
     */
    private function make(Student $student, array $asked, string $guardianId): ChildLeaveRequest
    {
        $today = $this->clock->today();
        ['first' => $first, 'last' => $last, 'reason' => $reason, 'note' => $note] = $asked;

        // Compared as dates: the school's today against the days as sent.
        if ($first->toDateString() < $today->toDateString()) {
            throw new Problem(422, ProblemCodes::CHILD_LEAVE_START_IN_PAST);
        }
        if ($last->toDateString() > $today->addDays(self::DAYS_AHEAD)->toDateString()) {
            throw new Problem(422, ProblemCodes::CHILD_LEAVE_TOO_FAR_AHEAD);
        }

        $days = $this->calendar->schoolDaysBetween($first, $last);
        if ($days === []) {
            throw new Problem(422, ProblemCodes::CHILD_LEAVE_NO_SCHOOL_DAY);
        }
        $first = $days[0];
        $last = $days[array_key_last($days)];

        if ($reason === LeaveReason::Other && $note === '') {
            throw new Problem(422, ProblemCodes::CHILD_LEAVE_NOTE_REQUIRED);
        }

        $sectionId = EnrolmentPlacement::query()
            ->coveringDate($first)
            ->whereHas('enrolment', fn (Builder $enrolment): Builder => $enrolment->where('student_id', $student->id)->where('status', '!=', EnrolmentStatus::Void))
            ->orderBy('starts_on', 'desc')
            ->value('section_id');
        if (! is_string($sectionId)) {
            // No section that day: no roll call to be away from, and no one to answer.
            throw ValidationException::withMessages(['first_day' => __('child_leave.not_placed')]);
        }

        $clash = ChildLeaveRequest::query()
            ->where('student_id', $student->id)
            ->whereIn('status', LeaveStatus::HOLDING)
            ->where('first_day', '<=', $last->toDateString())
            ->where('last_day', '>=', $first->toDateString())
            ->orderBy('first_day')
            ->first();
        if ($clash !== null) {
            throw new Problem(409, ProblemCodes::CHILD_LEAVE_OVERLAPS, extra: ['overlapping' => [
                'id' => $clash->id,
                'first_day' => $clash->first_day->toDateString(),
                'last_day' => $clash->last_day->toDateString(),
            ]]);
        }

        return new ChildLeaveRequest([
            'student_id' => $student->id,
            'section_id' => $sectionId,
            'asked_by_guardian_id' => $guardianId,
            'first_day' => $first->toDateString(),
            'last_day' => $last->toDateString(),
            'school_days' => count($days),
            'reason' => $reason,
            'note' => $note === '' ? null : $note,
            'status' => LeaveStatus::Waiting,
        ]);
    }

    /** Tells the section's roll-call taker on the first day (the class facilitator, else the principal), if any. */
    private function tell(ChildLeaveRequest $request, Student $student, string $guardianId): void
    {
        $section = Section::query()->with('schoolClass')->findOrFail($request->section_id);
        $taker = $this->rollCall->forSection($section, CarbonImmutable::instance($request->first_day));
        $to = $taker === null ? null : $this->audiences->staff($taker);
        if ($to === null) {
            return;
        }

        $name = $student->fullName();
        $by = Guardian::query()->findOrFail($guardianId)->name;
        $this->notifier->notify('attendance.child_leave_asked', $to, new AppNotice(
            __('attendance.notice.child_leave_asked.title', ['name' => $name]),
            __('attendance.notice.child_leave_asked.body', ['by' => $by, 'name' => $name, 'section' => $section->label(), 'dates' => $request->days(), 'reason' => $request->why()]),
            'attendance.child_leave',
            $request->id,
            $student->id,
        ));
    }

    private static function date(mixed $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', self::text($value), 'UTC') ?: throw new LogicException('Not a date.');
    }

    private static function text(mixed $value): string
    {
        // The validation above lets only strings through to here.
        return is_string($value) ? $value : throw new LogicException('Not text.');
    }
}
