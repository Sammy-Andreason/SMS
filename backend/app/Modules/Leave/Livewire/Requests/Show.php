<?php

declare(strict_types=1);

namespace App\Modules\Leave\Livewire\Requests;

use App\Modules\Leave\Actions\ApproveLeave;
use App\Modules\Leave\Actions\RejectLeave;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Queries\LeaveBalance;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeaveOverlaps;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveApprovalsService;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\LeaveYear;
use App\Platform\Http\Problem;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/leave/requests/{request}` (plan L5; leave.request.decide, checked on every request): one leave request as its
 * decider reads it (LeaveApprovalsService::view, the figures part 3's contract gives too): who asks and their position,
 * the type, dates, days and reason, when it was asked; the type's balance in its leave year (entitled, used, waiting
 * with this one, left if approved; for a leave year that has closed, what was had and what became of it, with a note
 * that the year closed, browser test M3); and who else is away on any of its days (LeaveOverlaps). While it waits, Approve
 * (an optional note) and Reject (a reason) each ask first in a confirm dialog, then run ApproveLeave or RejectLeave,
 * which check everything again; a refusal (decided meanwhile, over the balance, not theirs) shows above the page. A
 * request of the viewer's own is shown with no decision buttons.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    /** The decisions, each sent from its confirm dialog (the forms walk in ScreenPermissionsTest). */
    public const array SUBMITS = ['confirmApprove', 'confirmReject'];

    #[Locked]
    public string $requestId = '';

    public function boot(): void
    {
        $this->requirePermission(LeavePermission::REQUEST_DECIDE);
    }

    public function mount(LeaveRequest $request): void
    {
        $this->requestId = $request->id;
    }

    /** Opens the Approve dialog. */
    public function askApprove(): void
    {
        $this->requirePermission(LeavePermission::REQUEST_DECIDE);
        $this->ask('approve');
    }

    /** Opens the Reject dialog. */
    public function askReject(): void
    {
        $this->requirePermission(LeavePermission::REQUEST_DECIDE);
        $this->ask('reject');
    }

    public function confirmApprove(): void
    {
        $this->decide('approve');
    }

    public function confirmReject(): void
    {
        $this->decide('reject');
    }

    public function render(LeaveApprovalsService $approvals, LeaveOverlaps $overlaps, SchoolClock $clock, CurrentSchool $current): View
    {
        $request = $this->record();
        $view = $approvals->view($request);
        $own = $request->staff_id === $this->ownStaffId() || $request->submitted_by_user_id === Auth::id();
        $date = fn (CarbonImmutable $day): string => $day->format('D j M Y');
        $policies = app(LeavePolicies::class);
        $closed = $policies->isClosedFor($request->staff_id, $request->leave_type_id, $request->leave_year);

        return view('leave::livewire.request', [
            'view' => $view,
            'closedYear' => $closed ? LeaveYear::name($request->leave_year, $policies->startMonth()) : null,
            'closedParts' => $closed ? self::closedParts(app(LeaveBalances::class)->one($request->staff_id, $request->leave_type_id, $request->leave_year)) : [],
            'dates' => $view->firstDay->isSameDay($view->lastDay) ? $date($view->firstDay) : __('leave.request.range', ['from' => $date($view->firstDay), 'to' => $date($view->lastDay)]),
            'days' => LeaveDays::label($request->days),
            'askedAt' => $clock->local($view->askedAt)->format('j M Y, H:i'),
            'decidedAt' => $view->decidedAt === null ? null : $clock->local($view->decidedAt)->format('j M Y, H:i'),
            'statusLabel' => __('leave.requests.status.'.$view->status),
            'waits' => $view->status === 'waiting',
            'own' => $own,
            'mayDecide' => $view->status === 'waiting' && ! $own,
            'away' => array_map(fn (array $row): array => [
                'name' => $row['name'],
                'type' => $row['type'],
                'dates' => LeaveDays::range(CarbonImmutable::parse($row['from_date']), CarbonImmutable::parse($row['to_date'])),
                'status' => __('leave.requests.status.'.$row['status']),
            ], $overlaps->during($request->from_date, $request->to_date, $request->staff_id)),
            'confirmApprove' => __('leave.requests.approve_confirm', ['days' => LeaveDays::label($request->days), 'type' => mb_strtolower($view->leaveTypeName), 'name' => $view->staffName]),
            'confirmReject' => __('leave.requests.reject_confirm', ['name' => $view->staffName]),
            'backUrl' => route('leave.approvals', ['school' => $current->require()]),
        ])->title(__('leave.requests.show_title', ['name' => $view->staffName]));
    }

    /**
     * A closed year's balance as what was had and what became of it, in the order they add up (browser test M3).
     *
     * @return list<array{string, string}> each part's label and days
     */
    private static function closedParts(LeaveBalance $balance): array
    {
        return [
            [__('leave.staff.granted'), LeaveDays::number($balance->granted)],
            [__('leave.staff.carried_in'), LeaveDays::number($balance->carriedForward)],
            [__('leave.staff.adjusted'), LeaveDays::number($balance->adjusted)],
            [__('leave.staff.taken'), LeaveDays::number($balance->taken)],
            [__('leave.staff.carried_out'), LeaveDays::number($balance->carriedOut)],
            [__('leave.staff.lapsed'), LeaveDays::number($balance->lapsed)],
            [__('leave.staff.waiting'), LeaveDays::number($balance->waiting)],
        ];
    }

    /** Decides the request once the dialog is open for $question; a confirm with none open does nothing. */
    private function decide(string $question): void
    {
        $this->requirePermission(LeavePermission::REQUEST_DECIDE);
        if ($this->asked($question) === null) {
            return;
        }

        $request = $this->record();
        $approve = $question === 'approve';
        try {
            // A refused note or reason shows under the dialog's box, which stays open.
            $done = $this->attempt(fn () => $approve
                ? app(ApproveLeave::class)->handle($request, $this->reason)
                : app(RejectLeave::class)->handle($request, $this->reason), fields: ['note' => 'reason']);
        } catch (Problem $e) {
            $this->stopAsking();
            $this->addError('formError', __($e->problemCode, $e->replace));

            return;
        }

        if ($done) {
            $this->stopAsking();
            $this->showSaved(__($approve ? 'leave.requests.approved' : 'leave.requests.rejected', ['name' => $request->staff->name]));
        }
    }

    private function record(): LeaveRequest
    {
        return LeaveRequest::query()->with(['staff', 'type', 'decider'])->findOrFail($this->requestId);
    }
}
