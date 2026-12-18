<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeaveDeciders;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\LeaveYear;
use App\Modules\Leave\Support\WorkingDays;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use LogicException;

/**
 * The signed-in staff member asks for leave (plan L4, T22 to T25; the prototype's leaveErrors and requestLeave). Who
 * asks comes first: someone with no staff record here is told so (403 leave.not_staff), then the permission.
 *
 * Input: `id` (the client's UUIDv7, optional), `leave_type_id`, `from_date`, `to_date` (Y-m-d), `half_day` (default
 * false), `reason` (required, trimmed, at most 500 characters). Then, in one transaction holding the staff member's
 * `staff` row FOR UPDATE (LeaveLedgerWriter::lock: the lock every writer of their leave takes first, so two asks, or
 * an ask and an approval, take turns and each reads the balance the other left):
 *
 * - an `id` already stored here is that request, answered as it is before any rule (a retry would overlap itself);
 *   one of another staff member's requests is 409 resource.id_conflict;
 * - then the refusals, in this order: the type unknown or archived (422 leave.type_unavailable); the last day before
 *   the first (422 leave.request.dates_reversed); the first day in a leave year before this one or more than one
 *   ahead, or in a leave year already closed for this person and type, or before they joined (422
 *   leave.request.outside_leave_year, ruling T138, review minor 10); that leave year not opened for them and the
 *   type (409 leave.request.year_not_open); a span over 366 days (422 leave.request.too_long); no working day of theirs from the first to the last, for a type that counts
 *   working days (422 leave.request.no_school_day; calendar-day leave may fall wholly in the break, T167); a half day over
 *   more than one day, or on a day that is not a working day of theirs (422 leave.request.half_day_single_day, T172); a day
 *   shared with their waiting or approved request (409 leave.request.overlaps, the exclusion constraint behind it);
 *   more days than the year's balance less their waiting requests (409 leave.request.over_balance); nobody but them
 *   who could decide it (409 leave.request.no_approver, owner decision D29: LeaveDeciders less the requester, the same
 *   list that is told, so a request never waits with nobody to decide it).
 *
 * A working day is the person's own (WorkingDays, design 2026-12-18): a school day, and for someone who works during
 * student breaks a students-away weekday too, by the switch as its history has it on each day, read under the staff
 * row lock taken here.
 *
 * A request is charged wholly to the leave year of its first day, a span over the year start included (T22, T51). Its
 * days are counted once, as the calendar stands now (T24). After it is saved, everyone else who decides leave is told.
 */
final readonly class AskLeave
{
    /** The longest reason. */
    public const int REASON_MAX = 500;

    /** The longest span from the first to the last day. */
    public const int MAX_SPAN_DAYS = 366;

    /** The exclusion constraint that keeps a person's waiting and approved requests from sharing a day. */
    public const string NO_OVERLAP = 'leave_requests_no_overlap';

    private const string PRIMARY_KEY = 'leave_requests_pkey';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private WorkingDays $working,
        private LeaveLedgerWriter $writer,
        private LeavePolicies $policies,
        private LeaveBalances $balances,
        private LeaveDeciders $deciders,
        private Audiences $audiences,
        private Notifier $notifier,
    ) {}

    /**
     * @param  array<array-key, mixed>  $input
     *
     * @throws Problem 403 leave.not_staff
     * @throws Problem 409 resource.id_conflict
     * @throws Problem 409 leave.request.year_not_open
     * @throws Problem 409 leave.request.overlaps
     * @throws Problem 409 leave.request.over_balance
     * @throws Problem 409 leave.request.no_approver
     * @throws Problem 422 leave.type_unavailable
     * @throws Problem 422 leave.request.dates_reversed
     * @throws Problem 422 leave.request.outside_leave_year
     * @throws Problem 422 leave.request.too_long
     * @throws Problem 422 leave.request.no_school_day
     * @throws Problem 422 leave.request.half_day_single_day
     */
    public function handle(array $input): LeaveRequest
    {
        $this->current->require();
        $access = AccessContext::requireUser();
        $staffId = $access->staffId ?? throw new Problem(403, ProblemCodes::LEAVE_NOT_STAFF);
        if (! $access->can(LeavePermission::REQUEST_CREATE)) {
            throw new AuthorizationException;
        }

        // The shapes only: a reversed span and an unknown type are refusals of their own, in their order.
        $valid = Validator::make($input, [
            'id' => ['nullable', 'uuid:7'],
            'leave_type_id' => ['required', 'uuid'],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d'],
        ])->validate();
        $halfDay = FieldInput::bool($input['half_day'] ?? false, new FieldError('half_day', 'leave.request.half_day_invalid'));
        $reason = FieldInput::requiredText($input['reason'] ?? null, new FieldError('reason', 'leave.request.reason_required'), self::REASON_MAX);

        $asked = [
            'id' => is_string($valid['id'] ?? null) ? strtolower($valid['id']) : null,
            'type' => self::text($valid['leave_type_id']),
            'first' => self::date($valid['from_date']),
            'last' => self::date($valid['to_date']),
            'half_day' => $halfDay,
            'reason' => $reason,
        ];

        try {
            return Transactions::run(function () use ($asked, $staffId, $access): LeaveRequest {
                $staff = $this->writer->lock($staffId);

                if ($asked['id'] !== null && ($existing = LeaveRequest::query()->find($asked['id'])) !== null) {
                    return $existing->staff_id === $staffId ? $existing : throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
                }

                $request = $this->make($staff, $asked);

                // Last, once the request itself is sound: someone else who can sign in must be able to decide it
                // (owner decision D29, review M7). array_values() renumbers the list for the type checker; the check
                // and the loop read it the same either way, so that mutant is ignored.
                $deciders = array_values(array_diff($this->deciders->whoCanSignIn(), [$staff->id])); // @pest-mutate-ignore: UnwrapArrayValues
                if ($deciders === []) {
                    throw new Problem(409, ProblemCodes::LEAVE_REQUEST_NO_APPROVER);
                }

                if ($asked['id'] !== null) {
                    $request->id = $asked['id'];
                }
                $request->forceFill(['submitted_by_user_id' => $access->userId, 'submitted_at' => $this->clock->now()]);
                $request->save();
                $this->tell($request, $staff, $deciders);

                return $request;
            });
        } catch (QueryException $e) {
            // An id another school holds (this school's is found under the lock), or a request committed by a writer
            // that took no staff lock, met by the exclusion constraint.
            if (Violation::is($e, self::PRIMARY_KEY)) {
                throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
            }
            if (Violation::is($e, self::NO_OVERLAP)) {
                throw $this->overlap($staffId, $asked['first'], $asked['last']) ?? $e;
            }

            throw $e;
        }
    }

    /**
     * The new request, unsaved, once every rule has passed. Runs under the staff row lock.
     *
     * @param  array{id: string|null, type: string, first: CarbonImmutable, last: CarbonImmutable, half_day: bool, reason: string}  $asked
     */
    private function make(Staff $staff, array $asked): LeaveRequest
    {
        ['first' => $first, 'last' => $last, 'half_day' => $halfDay] = $asked;

        // 1. The type.
        $type = LeaveType::query()->whereKey($asked['type'])->whereNull('archived_at')->first()
            ?? throw new Problem(422, ProblemCodes::LEAVE_TYPE_UNAVAILABLE);

        // 2. The dates' order.
        if ($last->lessThan($first)) {
            throw new Problem(422, ProblemCodes::LEAVE_REQUEST_DATES_REVERSED);
        }

        // 3. The leave year of the first day: this one or the next, not closed for them, not before they joined (review
        //    minor 10), opened for them; a year at most.
        $startMonth = $this->policies->startMonth();
        $year = LeaveYear::containing($first, $startMonth);
        $current = LeaveYear::containing($this->clock->today(), $startMonth);
        $joined = $staff->joined_on?->toDateString();
        if ($year < $current || $year > $current + 1 || $this->policies->isClosedFor($staff->id, $type->id, $year)
            || ($joined !== null && $first->toDateString() < $joined)) {
            throw new Problem(422, ProblemCodes::LEAVE_REQUEST_OUTSIDE_LEAVE_YEAR);
        }
        if (! $this->policies->isOpenedFor($staff->id, $type->id, $year)) {
            throw $this->notOpen($staff, $type, $year, $startMonth);
        }
        if ($first->diffInDays($last) + 1 > self::MAX_SPAN_DAYS) {
            throw new Problem(422, ProblemCodes::LEAVE_REQUEST_TOO_LONG);
        }

        // 4. At least one working day of theirs, for a type that counts working days. Calendar-day leave counts every day, so it may
        //    fall wholly in the school break (controller ruling T167).
        if ($type->counting === LeaveCounting::SchoolDays && $this->working->count($staff->id, $first, $last) === 0) {
            throw new Problem(422, ProblemCodes::LEAVE_REQUEST_NO_SCHOOL_DAY);
        }

        // 5. A half day is one working day of theirs. (A working-day type's half day off work stopped at step 4; a calendar-day
        //    type's stops here, ruling T172.)
        if ($halfDay && (! $first->equalTo($last) || ! $this->working->isWorkingDay($staff->id, $first))) {
            throw new Problem(422, ProblemCodes::LEAVE_REQUEST_HALF_DAY_SINGLE_DAY);
        }

        // 6. No day shared with their waiting or approved requests.
        $clash = $this->overlap($staff->id, $first, $last);
        if ($clash !== null) {
            throw $clash;
        }

        // 7. Within what is left of the year's balance after their waiting requests.
        $days = LeaveDays::count($type, $first, $last, $halfDay, $this->working, $staff->id);
        $balance = $this->balances->one($staff->id, $type->id, $year);
        if ($days > $balance->available) {
            // Each `(string)` in this class is for the type checker: __() of a key with text, and a number in a
            // replacement, read the same without it, so those mutants are ignored.
            throw new Problem(409, ProblemCodes::LEAVE_REQUEST_OVER_BALANCE, replace: [
                'days' => LeaveDays::label($days),
                'who' => (string) __('leave.request.over_balance.you'), // @pest-mutate-ignore: RemoveStringCast
                'available' => LeaveDays::label(max(0.0, $balance->available)),
                'type' => mb_strtolower($type->name),
                'after' => $balance->waiting > 0 ? (string) __('leave.request.over_balance.after_waiting') : '', // @pest-mutate-ignore: RemoveStringCast
            ]);
        }

        return new LeaveRequest([
            'staff_id' => $staff->id,
            'leave_type_id' => $type->id,
            'from_date' => $first->toDateString(),
            'to_date' => $last->toDateString(),
            'half_day' => $halfDay,
            'days' => $days,
            'leave_year' => $year,
            'reason' => $asked['reason'],
            'status' => LeaveRequestStatus::Waiting,
        ]);
    }

    /** The 409 naming their first waiting or approved request sharing a day with $first to $last, or null. */
    private function overlap(string $staffId, CarbonImmutable $first, CarbonImmutable $last): ?Problem
    {
        $clash = LeaveRequest::query()
            ->where('staff_id', $staffId)
            ->whereIn('status', [LeaveRequestStatus::Waiting, LeaveRequestStatus::Approved])
            ->where('from_date', '<=', $last->toDateString())
            ->where('to_date', '>=', $first->toDateString())
            ->orderBy('from_date')
            ->first();

        return $clash === null ? null : new Problem(409, ProblemCodes::LEAVE_REQUEST_OVERLAPS, replace: [
            'status' => (string) __('leave.request.overlaps.'.$clash->status->value), // @pest-mutate-ignore: RemoveStringCast
            'range' => LeaveDays::range($clash->from_date, $clash->to_date),
        ]);
    }

    /**
     * 409 year_not_open. Before the school's first Grant now nothing is set up; after it, a type with no policy in force
     * that year starts in a later one (review minor 1), and otherwise the year opens on the daily run: on its first day
     * for a year to come, else on the next run (a type added today, a joiner, the minutes on a year's first day before
     * the 00:30 UTC run), never before the person joined.
     */
    private function notOpen(Staff $staff, LeaveType $type, int $year, int $startMonth): Problem
    {
        if (! $this->policies->everOpened()) {
            return self::yearNotOpen((string) __('leave.request.year_not_open.not_set_up')); // @pest-mutate-ignore: RemoveStringCast
        }
        if ($this->policies->for($type, $year) === null) {
            return self::yearNotOpen((string) __('leave.request.year_not_open.later_year')); // @pest-mutate-ignore: RemoveStringCast
        }

        // The next daily run (00:30 UTC), as the school's date; compared as Y-m-d text, so no time zone counts.
        $now = $this->clock->now()->utc();
        $run = $now->setTime(0, 30);
        $nextRun = $this->clock->local($now->lessThan($run) ? $run : $run->addDay())->toDateString();
        $opens = max(LeaveYear::start($year, $startMonth)->toDateString(), $nextRun, $staff->joined_on?->toDateString() ?? $nextRun);

        return self::yearNotOpen((string) __('leave.request.year_not_open.opens_on', [ // @pest-mutate-ignore: RemoveStringCast
            'year' => (string) $year, // @pest-mutate-ignore: RemoveStringCast
            'date' => CarbonImmutable::parse($opens)->translatedFormat('j M Y'),
        ]));
    }

    /**
     * The one maker of 409 year_not_open: its lang text is the whole sentence `:detail` (ruling T139), so every
     * refusal must name it, or the person would read ":detail" (AskLeaveTest pins that nothing else throws the code).
     */
    private static function yearNotOpen(string $detail): Problem
    {
        return new Problem(409, ProblemCodes::LEAVE_REQUEST_YEAR_NOT_OPEN, replace: ['detail' => $detail]);
    }

    /**
     * Tells everyone else who decides leave (LeaveDeciders less the requester), each through their staff record.
     *
     * @param  list<string>  $deciders
     */
    private function tell(LeaveRequest $request, Staff $staff, array $deciders): void
    {
        $type = LeaveType::query()->findOrFail($request->leave_type_id);
        $notice = new AppNotice(
            (string) __('leave.notice.request_submitted.title'), // @pest-mutate-ignore: RemoveStringCast
            (string) __('leave.notice.request_submitted.body', [ // @pest-mutate-ignore: RemoveStringCast
                'name' => $staff->name,
                'days' => LeaveDays::label($request->days),
                'type' => mb_strtolower($type->name),
                'range' => LeaveDays::range($request->from_date, $request->to_date),
            ]),
            'leave.request',
            $request->id,
        );

        foreach ($deciders as $deciderId) {
            $to = $this->audiences->staff($deciderId);
            if ($to !== null) {
                $this->notifier->notify('leave.request_submitted', $to, $notice);
            }
        }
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
