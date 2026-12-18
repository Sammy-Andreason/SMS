<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\PeriodQueries;
use App\Modules\Ledger\Reports\LedgerReport;
use App\Modules\Ledger\Support\CloseChecklist;
use App\Modules\Ledger\Support\LedgerCloseChecks;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/books/periods` (design 3.12, 3.15, 7.2; plan G4; D43): each financial year's twelve months with their status and
 * who closed them; the next month to close (the earliest open one from the switch-over month on) with its checklist,
 * each line passed, blocking, or a warning with a box for the reason it is closed over; Close once the month has
 * ended (ledger.period.close, in a confirm dialog naming the month: ClosePeriod, which runs the checklist again after its
 * lock; before then a line says the day it may be closed); Reopen on the latest closed month (ledger.period.reopen,
 * with a reason, in a confirm dialog: ReopenPeriod); and the event log, newest first, with each close's reasons.
 * Seen by whoever may see the books (ledger.journal.view). A reason box is keyed by reasonField() (a check's name has
 * dots, which Livewire would read as a path). The checklist is worked out only for whoever may close, at most once a
 * request (checks()). A closed month's month-end pack is queued from its own panel here (MonthEndPackPanel, for
 * ledger.report.view; plan G5), told after a close or a reopen so its list follows.
 */
#[Layout('ui::layouts.school')]
class Periods extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    public const string PERMISSION = 'ledger.journal.view';

    /** How many events the log shows. */
    private const int EVENTS = 50;

    /** @var array<string, string> reasonField(check name) => the reason typed */
    public array $reasons = [];

    /** @var array<string, list<CloseCheckResult>> month id => its checklist, this request only (private: never sent out) */
    private array $checklists = [];

    public function mount(): void
    {
        $this->requirePermission(self::PERMISSION);
    }

    /** The key of $name's reason box in $reasons. */
    public static function reasonField(string $name): string
    {
        return str_replace('.', '__', $name);
    }

    /**
     * Opens the Close dialog for the month the screen shows ($periodId), naming it, to whoever may close. While a check
     * that blocks fails for it, no dialog opens: the refusal ClosePeriod would give shows above the checklist, once
     * (browser test M16; which checks block is ClosePeriod's, unchanged).
     */
    public function askClose(string $periodId): void
    {
        $this->requirePermission(ClosePeriod::PERMISSION);
        abort_unless(Str::isUuid($periodId), 403);
        $next = $this->nextToClose();
        $blocking = $next?->id === $periodId ? self::blocking($this->checks($next)) : [];
        if ($blocking !== []) {
            $this->stopAsking();
            $this->attempt(fn () => throw new FieldError('form', 'ledger.close.blocked', ['checks' => implode(', ', array_map(fn (CloseCheckResult $result): string => CloseChecklist::label($result->name), $blocking))]));

            return;
        }
        $this->ask('close', $periodId);
    }

    /**
     * The checks of $results that fail and block the close.
     *
     * @param  list<CloseCheckResult>  $results
     * @return list<CloseCheckResult>
     */
    private static function blocking(array $results): array
    {
        return array_values(array_filter($results, fn (CloseCheckResult $result): bool => ! $result->passed && $result->blocks));
    }

    /**
     * The dialog's confirm: closes the month it was opened for. A refusal (a reason missing, a check blocking) stays in
     * the dialog, which stays open showing it (live test M2): Cancel goes back to the checklist to put it right.
     */
    public function confirmClose(): void
    {
        $this->requirePermission(ClosePeriod::PERMISSION);
        $periodId = $this->asked('close');
        if ($periodId === null) {
            return;
        }

        if ($this->close($periodId)) {
            $this->closeKeepingErrors();
        }
    }

    /**
     * Closes the month the screen showed ($periodId), with the reasons typed for its warnings; refused in words when it
     * is no longer the next to close (closed or reopened meanwhile: the reasons were typed for it). True when closed.
     */
    private function close(string $periodId): bool
    {
        $next = $this->nextToClose();

        $overrides = [];
        foreach ($this->reasons as $field => $reason) {
            $overrides[str_replace('__', '.', $field)] = $reason;
        }
        if ($this->attempt(fn () => app(ClosePeriod::class)->handle($next?->id === $periodId ? $next : throw new FieldError('form', 'ledger.periods.moved_on'), $overrides))) {
            $this->reasons = [];
            $this->dispatch(MonthEndPackPanel::MONTHS_CHANGED);
            $this->showSaved(__('ledger.periods.closed_done', ['month' => self::month($next)]));

            return true;
        }

        return false;
    }

    /** Opens the Reopen dialog for the latest closed month, to the principal. */
    public function askReopen(string $periodId): void
    {
        $this->requirePermission(ReopenPeriod::PERMISSION);
        abort_unless(PeriodQueries::latestClosed()?->id === $periodId, 403);
        $this->ask('reopen', $periodId);
    }

    /** The dialog's confirm: reopens the month with the reason typed. */
    public function confirmReopen(): void
    {
        $this->requirePermission(ReopenPeriod::PERMISSION);
        $periodId = $this->asked('reopen');
        $period = $periodId === null ? null : FiscalPeriod::query()->find($periodId);
        if ($period === null) {
            return;
        }

        if ($this->attempt(fn () => app(ReopenPeriod::class)->handle($period, $this->reason))) {
            $this->stopAsking();
            $this->dispatch(MonthEndPackPanel::MONTHS_CHANGED);
            $this->showSaved(__('ledger.periods.reopened_done', ['month' => self::month($period)]));
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }

    public function render(): View
    {
        $this->requirePermission(self::PERMISSION);
        $school = app(CurrentSchool::class)->require();
        $next = $this->nextToClose();
        $mayClose = $next !== null && $this->may(ClosePeriod::PERMISSION);
        $latest = PeriodQueries::latestClosed();
        $events = LedgerPeriodEvent::query()->latest('at')->orderByDesc('id')->limit(self::EVENTS)->get();
        $periods = FiscalPeriod::query()->orderBy('starts_on')->get();
        // A month before the books began is never closed (ClosePeriod refuses it): it says so (live test M13).
        $from = LedgerCloseChecks::firstMonth(app(BooksSetup::class)->switchOverDate());
        $userIds = array_unique([...$periods->map(fn (FiscalPeriod $period): string => (string) $period->closed_by_user_id)->all(), ...$events->map(fn (LedgerPeriodEvent $event): string => $event->by_user_id)->all()]);
        $names = User::query()->whereKey(array_values(array_filter($userIds, fn (string $id): bool => $id !== '')))->get(['id', 'display_name'])
            ->mapWithKeys(fn (User $user): array => [$user->id => (string) $user->display_name])->all();

        return view('ledger::livewire.periods', [
            'years' => FiscalYear::query()->orderBy('starts_on')->get()->map(fn (FiscalYear $year): array => [
                'name' => $year->name,
                'months' => $periods->where('fiscal_year_id', $year->id)->values()->map(fn (FiscalPeriod $period): array => [
                    'id' => $period->id,
                    'month' => self::month($period),
                    'closed' => $period->status === PeriodStatus::Closed,
                    'beforeBooks' => $from !== null && $period->status !== PeriodStatus::Closed && $period->starts_on->toDateString() < $from,
                    'closedBy' => $period->status === PeriodStatus::Closed ? __('ledger.periods.closed_by', [
                        'who' => $names[(string) $period->closed_by_user_id] ?? '',
                        'when' => $period->closed_at?->setTimezone($school->timezone)->format('j M Y') ?? '',
                    ]) : null,
                ])->all(),
            ])->all(),
            'next' => $next === null ? null : self::month($next),
            'nextId' => $next?->id,
            'checks' => $next === null || ! $mayClose ? [] : array_map(fn (CloseCheckResult $result): array => [
                'name' => $result->name,
                'field' => self::reasonField($result->name),
                'label' => CloseChecklist::label($result->name),
                'passed' => $result->passed,
                'blocks' => $result->blocks,
                'message' => $result->message,
                'hint' => self::reasonHint($result->name),
            ], $this->checks($next)),
            'mayClose' => $mayClose,
            // A check that blocks fails: Close is not offered until it is put right (browser test M16).
            'blocked' => $next !== null && $mayClose && self::blocking($this->checks($next)) !== [],
            // A month closes only after its last day (ClosePeriod refuses it before): the day it may be, while it may not.
            'notEnded' => $next === null || ClosePeriod::firstDayToClose($next)->toDateString() <= app(SchoolClock::class)->today()->toDateString()
                ? null : ReportDates::dayText(ClosePeriod::firstDayToClose($next)),
            'closeMonth' => $this->asking === 'close' ? self::month(FiscalPeriod::query()->find($this->askingAbout)) : null,
            'reopenable' => $latest !== null && $this->may(ReopenPeriod::PERMISSION) ? $latest->id : null,
            'reopenMonth' => $latest === null ? null : self::month($latest),
            'events' => $events->map(fn (LedgerPeriodEvent $event): array => [
                'id' => $event->id,
                'month' => self::month($periods->firstWhere('id', $event->fiscal_period_id)),
                'action' => __('ledger.periods.event.'.$event->action->value),
                'who' => $names[$event->by_user_id] ?? '',
                'when' => $event->at->setTimezone($school->timezone)->format('j M Y, H:i'),
                'reason' => $event->reason,
                'overrides' => array_map(fn (string $name, string $reason): string => CloseChecklist::label($name).': '.$reason, array_keys($event->overrides ?? []), array_values($event->overrides ?? [])),
            ])->all(),
            'mayPack' => $this->may(LedgerReport::PERMISSION),
        ])->title(__('ledger.periods.title'));
    }

    /**
     * $period's close checklist, worked out at most once a request (a month's own key: after a close the next month is
     * another).
     *
     * @return list<CloseCheckResult>
     */
    private function checks(FiscalPeriod $period): array
    {
        return $this->checklists[$period->id] ??= app(CloseChecklist::class)->run($period);
    }

    /** The next month to close: the earliest open one from the switch-over month on, if any. */
    private function nextToClose(): ?FiscalPeriod
    {
        $from = LedgerCloseChecks::firstMonth(app(BooksSetup::class)->switchOverDate());

        return FiscalPeriod::query()->where('status', PeriodStatus::Open)
            ->when($from !== null, fn ($query) => $query->where('starts_on', '>=', $from))
            ->orderBy('starts_on')->first();
    }

    /**
     * The hint under a warning's reason box, fitted to the warning (live test M13): a count asks what was counted and
     * by whom, a bank or a bill why it can wait; any other warning the general hint.
     */
    private static function reasonHint(string $check): string
    {
        $key = "ledger.periods.reason_hint.{$check}";

        return Lang::has($key) ? (string) __($key) : (string) __('ledger.periods.reason_hint');
    }

    private static function month(?FiscalPeriod $period): string
    {
        return $period === null ? '' : LedgerText::month($period->starts_on);
    }
}
