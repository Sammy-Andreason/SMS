<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions\Concerns;

use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Support\DeciderNames;
use App\Modules\Leave\Support\LeaveDays;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use Carbon\CarbonImmutable;

/**
 * What ApproveLeave and RejectLeave share (plan L5, T27, T52): who may decide, the request locked while it waits, the
 * decision written, and the staff member told.
 */
trait DecidesLeave
{
    /**
     * ApprovalGuard first (leave.request.decide, never the request's maker), then never the staff member's own request
     * whoever submitted it (T27: the principal's own leave goes to the school admin). Every refusal is 403
     * leave.request.not_yours_to_decide; only the maker and the staff member are told their own leave is decided by
     * someone else (L5 review m2).
     *
     * @throws Problem 403 leave.request.not_yours_to_decide
     */
    private static function assertMayDecide(ApprovalGuard $guard, LeaveRequest $request, AccessContext $access): void
    {
        try {
            $guard->assertMayDecide($request);
        } catch (ApprovalRefused $e) {
            throw self::notYours($e->messageKey === ApprovalRefused::MAKER);
        }

        if ($access->staffId !== null && $access->staffId === $request->staff_id) {
            throw self::notYours(own: true);
        }
    }

    /**
     * The one maker of 403 not_yours_to_decide: its lang text ends in `:why`, which every refusal fills. (Here and in
     * tell(), `(string) __()` of a key with text is a string either way: the cast is for the type checker, and its
     * mutant is ignored.)
     */
    private static function notYours(bool $own): Problem
    {
        return new Problem(403, ProblemCodes::LEAVE_REQUEST_NOT_YOURS_TO_DECIDE, replace: [
            'why' => $own ? (string) __('leave.request.not_yours_to_decide.own') : '', // @pest-mutate-ignore: RemoveStringCast
        ]);
    }

    /**
     * The staff member's row lock first (LeaveLedgerWriter::lock, the lock every writer of their leave and their day
     * takes), then the request re-read FOR UPDATE: the order of AskLeave and CancelLeave (T52), so a cancel and a
     * decision, or two decisions, take turns and the second finds it decided. Only a waiting request is decided.
     *
     * @throws Problem 409 leave.request.not_waiting
     */
    private static function lockWaiting(LeaveLedgerWriter $writer, LeaveRequest $request): LeaveRequest
    {
        $writer->lock($request->staff_id);
        $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($request->id);
        if ($locked->status !== LeaveRequestStatus::Waiting) {
            throw new Problem(409, ProblemCodes::LEAVE_REQUEST_NOT_WAITING);
        }

        return $locked;
    }

    /** The decision on $locked: its status, who decided, when, how, and the note (on its audit event too). */
    private static function record(LeaveRequest $locked, ApprovalDecision $decision, ?string $note, string $userId, CarbonImmutable $at): void
    {
        $locked->forceFill([
            'status' => $decision === ApprovalDecision::Approved ? LeaveRequestStatus::Approved : LeaveRequestStatus::Rejected,
            'decided_by_user_id' => $userId,
            'decided_at' => $at,
            'decision' => $decision,
            'decision_reason' => $note,
        ])->withAuditReason($note)->save();
    }

    /**
     * Tells the staff member (inbox, push, email) how $locked was decided and by whom (the name on the decider's staff
     * record here, as the app's decided_by shows it, else "the office": never the sign-in name, review Minor 8), with the note when there is one. A rejection says the balance is unchanged, or,
     * when its leave year had closed ($lapsed), that the days lapsed (review m2).
     */
    private static function tell(Audiences $audiences, Notifier $notifier, LeaveRequest $locked, string $deciderUserId, bool $lapsed = false): void
    {
        $to = $audiences->staff($locked->staff_id);
        if ($to === null) {
            return;
        }

        $word = $locked->decision === ApprovalDecision::Approved ? 'approved' : 'rejected';
        $key = 'leave.notice.request_decided';
        $type = mb_strtolower(LeaveType::query()->findOrFail($locked->leave_type_id)->name);
        $body = (string) __("{$key}.{$word}.body", [ // @pest-mutate-ignore: RemoveStringCast
            'type' => $type,
            'range' => LeaveDays::range($locked->from_date, $locked->to_date),
            'days' => LeaveDays::label($locked->days),
            'decider' => app(DeciderNames::class)->staffName(User::query()->findOrFail($deciderUserId)) ?? (string) __("{$key}.office"), // @pest-mutate-ignore: RemoveStringCast
        ]);
        if ($word === 'rejected') {
            $body .= (string) __("{$key}.rejected.".($lapsed ? 'lapsed' : 'unchanged'), ['type' => $type]); // @pest-mutate-ignore: RemoveStringCast
        }
        if ($locked->decision_reason !== null) {
            $body .= (string) __("{$key}.note", ['note' => $locked->decision_reason]); // @pest-mutate-ignore: RemoveStringCast
        }

        $notifier->notify('leave.request_decided', $to, new AppNotice(
            (string) __("{$key}.{$word}.title"), // @pest-mutate-ignore: RemoveStringCast
            $body,
            'leave.request',
            $locked->id,
            emailSubject: (string) __("{$key}.subject"), // @pest-mutate-ignore: RemoveStringCast
        ));
    }
}
