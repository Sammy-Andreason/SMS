<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\Actions\Concerns\DecidesLeave;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\WorkingDays;
use App\Modules\People\Models\Staff;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * Approves a waiting leave request (plan L5, T27 to T31; the prototype's decideLeave), with an optional note of at most
 * 500 characters: by a holder of leave.request.decide who is not the staff member asking (ApprovalGuard, then the
 * staff member's own request refused whoever submitted it; 403 leave.request.not_yours_to_decide).
 *
 * In one transaction, holding the staff member's row (LeaveLedgerWriter::lock) and then the request FOR UPDATE: only a
 * waiting request (409 leave.request.not_waiting); its days still within its leave year's balance (409
 * leave.request.over_balance; the balance already holds this request's days back, so the other waiting requests do
 * not count against it); its taken line written in its own leave year, a closed one included (T19: the days held back
 * there are taken there); the decision. When it covers today and today is a working day of the staff member's (WorkingDays,
 * design 2026-12-18), today's day becomes leave
 * (source leave_approval), unless they are already present (T31): written under the same staff row lock, as every
 * writer of a person's day holds it (T134). Then the staff member is told.
 */
final readonly class ApproveLeave
{
    use DecidesLeave;

    /** The longest note. */
    public const int NOTE_MAX = 500;

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private WorkingDays $working,
        private ApprovalGuard $guard,
        private LeaveLedgerWriter $writer,
        private LeaveBalances $balances,
        private Audiences $audiences,
        private Notifier $notifier,
    ) {}

    /**
     * @throws Problem 403 leave.request.not_yours_to_decide
     * @throws Problem 409 leave.request.not_waiting
     * @throws Problem 409 leave.request.over_balance
     * @throws FieldError on `note`, longer than 500 characters
     */
    public function handle(LeaveRequest $request, ?string $note): void
    {
        $this->current->require();
        $access = AccessContext::requireUser();
        self::assertMayDecide($this->guard, $request, $access);
        $note = FieldInput::text($note, new FieldError('note', 'leave.request.note_too_long'), self::NOTE_MAX);

        Transactions::run(function () use ($request, $note, $access): void {
            $locked = self::lockWaiting($this->writer, $request);

            $balance = $this->balances->one($locked->staff_id, $locked->leave_type_id, $locked->leave_year);
            if ($locked->days > $balance->balance) {
                throw new Problem(409, ProblemCodes::LEAVE_REQUEST_OVER_BALANCE, replace: [
                    'days' => LeaveDays::label($locked->days),
                    // Told to the decider, about the staff member's balance. (__() of a key with text is a string: the
                    // cast is for the type checker, so its mutant is ignored.)
                    'who' => (string) __('leave.request.over_balance.staff', ['name' => Staff::query()->findOrFail($locked->staff_id)->name]), // @pest-mutate-ignore: RemoveStringCast
                    'available' => LeaveDays::label(max(0.0, $balance->balance)),
                    'type' => mb_strtolower(LeaveType::query()->findOrFail($locked->leave_type_id)->name),
                    'after' => '',
                ]);
            }

            $this->writer->take($locked);
            self::record($locked, ApprovalDecision::Approved, $note, $access->userId, $this->clock->now());
            $this->markToday($locked, $access->userId);
            self::tell($this->audiences, $this->notifier, $locked, $access->userId);
        });
    }

    /**
     * Today's day of the staff member, when $approved covers it and it is a working day of theirs: leave, unless
     * present. Their row is read here, inside the transaction that already holds it FOR UPDATE (lockWaiting).
     */
    private function markToday(LeaveRequest $approved, string $userId): void
    {
        $today = $this->clock->today()->toDateString();
        if ($today < $approved->from_date->toDateString() || $today > $approved->to_date->toDateString()) {
            return;
        }
        if (! $this->working->isWorkingDay(Staff::query()->findOrFail($approved->staff_id), $this->clock->today())) {
            return;
        }

        $day = StaffAttendanceDay::query()->where('staff_id', $approved->staff_id)->where('date', $today)->first();
        $leave = ['status' => StaffDayStatus::Leave, 'source' => StaffDaySource::LeaveApproval, 'checked_in_at' => null, 'marked_by_user_id' => $userId];

        if ($day === null) {
            StaffAttendanceDay::query()->create(['staff_id' => $approved->staff_id, 'date' => $today, ...$leave]);
        } elseif ($day->status !== StaffDayStatus::Present) {
            $day->update($leave);
        }
    }
}
