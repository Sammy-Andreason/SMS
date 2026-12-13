<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Livewire;

use App\Modules\Attendance\Actions\DecideHeldEvent;
use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Queries\HeldEvents;
use App\Modules\Attendance\ReviewDecision;
use App\Modules\People\Models\Enrolment;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/attendance/review`: the attendance held for review (B7; attendance.review.decide, the principal's and the school
 * admin's, checked on every request). The undecided held events, oldest first: the student, the section, the day, the
 * change ("Absent, was present"), who recorded it, and when it was recorded and received. Accept and Decline each ask
 * first (a confirm dialog naming the student) and then call DecideHeldEvent, which applies an accepted change only
 * when it is still the latest recorded. A change decided meanwhile (another tab, another person) is refused in words.
 */
#[Layout('ui::layouts.school')]
class Review extends Component
{
    use AsksToConfirm, RequiresPermission;

    /** The decisions, each sent from its confirm dialog (the forms walk in ScreenPermissionsTest). */
    public const array SUBMITS = ['confirmAccept', 'confirmDecline'];

    /** How many held changes the list shows at most, oldest first. */
    public const int SHOWN = 200;

    public function boot(): void
    {
        $this->requirePermission(AttendancePermission::REVIEW_DECIDE);
    }

    /** Opens the Accept dialog for held event $eventId. */
    public function askAccept(string $eventId): void
    {
        abort_unless(Str::isUuid($eventId), 403);
        $this->ask('accept', $eventId);
    }

    /** Opens the Decline dialog for held event $eventId. */
    public function askDecline(string $eventId): void
    {
        abort_unless(Str::isUuid($eventId), 403);
        $this->ask('decline', $eventId);
    }

    public function confirmAccept(): void
    {
        $this->decide('accept', ReviewDecision::Accepted);
    }

    public function confirmDecline(): void
    {
        $this->decide('decline', ReviewDecision::Declined);
    }

    public function render(HeldEvents $held, SchoolClock $clock): View
    {
        $time = fn (CarbonImmutable|\DateTimeInterface $at): string => $clock->local($at)->format('j M Y, H:i');

        $rows = array_map(fn (array $row): array => [
            'id' => $row['id'],
            'student' => $row['student'],
            'section' => $row['section'],
            'day' => $row['period'] === null
                ? $row['date']->format('D j M Y')
                : __('attendance.review.day_period', ['day' => $row['date']->format('D j M Y'), 'period' => $row['period']]),
            'change' => __('attendance.review.change', [
                'to' => __('attendance.mark_status.'.$row['to']->value),
                'from' => Str::lower((string) __('attendance.mark_status.'.$row['from']->value)),
            ]),
            'recordedBy' => $row['recordedBy'],
            'recordedAt' => $time($row['recordedAt']),
            'receivedAt' => $time($row['receivedAt']),
        ], $held->oldest(self::SHOWN));

        return view('attendance::livewire.review', [
            'rows' => $rows,
            'total' => $rows === [] ? 0 : $held->count(),
            'askedStudent' => $this->asking === '' ? null : $this->studentOf($this->askingAbout),
        ])->title(__('attendance.review.title'));
    }

    /** Decides the event the dialog was opened for, once it is open for $question; a confirm with none open does nothing. */
    private function decide(string $question, ReviewDecision $decision): void
    {
        $this->requirePermission(AttendancePermission::REVIEW_DECIDE);
        $eventId = $this->asked($question);
        if ($eventId === null) {
            return;
        }
        $event = AttendanceMarkEvent::query()->findOrFail($eventId);
        $this->stopAsking();

        try {
            app(DecideHeldEvent::class)->handle($event, $decision);
        } catch (Problem $e) {
            if ($e->problemCode !== ProblemCodes::ATTENDANCE_HELD_EVENT_DECIDED) {
                throw $e;
            }
            $this->addError('formError', __(ProblemCodes::ATTENDANCE_HELD_EVENT_DECIDED));

            return;
        }

        if ($decision === ReviewDecision::Declined) {
            $this->showSaved(__('attendance.review.declined'));

            return;
        }
        $stands = AttendanceMark::query()->where('session_id', $event->session_id)->where('enrolment_id', $event->enrolment_id)->value('winning_event_id') === $event->id;
        $this->showSaved(__($stands ? 'attendance.review.accepted' : 'attendance.review.accepted_later_stands'));
    }

    private function showSaved(string $status): void
    {
        session()->now('status', $status);
    }

    /** The name of the student held event $eventId is about ('' when there is no such event). */
    private function studentOf(string $eventId): string
    {
        $enrolmentId = AttendanceMarkEvent::query()->whereKey($eventId)->value('enrolment_id');

        return is_string($enrolmentId) ? (Enrolment::query()->with('student')->find($enrolmentId)?->student?->fullName() ?? '') : '';
    }
}
