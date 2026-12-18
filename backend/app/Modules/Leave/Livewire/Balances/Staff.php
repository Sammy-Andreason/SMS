<?php

declare(strict_types=1);

namespace App\Modules\Leave\Livewire\Balances;

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Queries\LeaveBalance;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\LeaveYear;
use App\Modules\People\Models\Staff as StaffMember;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/leave/staff/{staff}` (plan L2; leave.balance.view_all, checked on every request): one staff member's leave for the
 * leave year chosen, per type: the balance and its parts (granted, carried in and out, adjusted, taken, lapsed,
 * waiting, available) and the ledger lines of the year (date, what, days, the note or the request's dates). Adjust
 * (leave.balance.adjust only) adds days to, or takes days from, a type with a note (AdjustLeaveBalance): in the year
 * shown while days may still be recorded against it (the year before, for the first 30 days of the current one, D27),
 * else in the current leave year: on any other year's page the form is not offered, only a note naming the year it
 * would change (browser test M5). The current year's page points to the year before while it may still be adjusted,
 * only when that year is offered for this person (M6). Each year is named with its dates (M7).
 */
#[Layout('ui::layouts.school')]
class Staff extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $staffId = '';

    #[Url]
    public string $year = '';

    public string $adjustType = '';

    public string $adjustDays = '';

    public string $adjustNote = '';

    /**
     * The year Adjust names on the page as last drawn: Save sends it as it was, so a page drawn for the year before
     * whose 30 days run out before Save is refused (`year_closed`), never moved to the current year (review I1).
     */
    #[Locked]
    public ?int $adjustFor = null;

    /** This request's staff row (not state). */
    private ?StaffMember $loaded = null;

    public function boot(): void
    {
        $this->requirePermission(LeavePermission::BALANCE_VIEW_ALL);
    }

    public function mount(StaffMember $staff): void
    {
        $this->staffId = $staff->id;
        $this->loaded = $staff;
        $this->year = (string) $this->shownYear();
    }

    /** Adjust's save: the days and note to the type chosen, in the current leave year. */
    public function saveAdjustment(): void
    {
        $this->requirePermission(LeavePermission::BALANCE_ADJUST);
        $this->resetErrorBag();

        $type = $this->adjustType === '' ? null : LeaveType::query()->find($this->adjustType);
        if (! $type instanceof LeaveType) {
            $this->addError('adjustType', __('leave.adjust.type_required'));

            return;
        }

        // Typed as digits with at most one decimal, signed; anything else is 0, which the Action refuses in words.
        $typed = trim($this->adjustDays);
        $days = preg_match('/^[-+]?\d{1,3}(\.\d)?$/', $typed) === 1 ? (float) $typed : 0.0;
        $staff = $this->record();

        $year = $this->adjustFor ?? $this->adjustYear();

        if ($this->attempt(fn () => app(AdjustLeaveBalance::class)->handle($staff, $type, $days, $this->adjustNote, $year), fields: ['days' => 'adjustDays', 'note' => 'adjustNote', 'type' => 'adjustType'])) {
            $this->adjustType = '';
            $this->adjustDays = '';
            $this->adjustNote = '';
            $this->showSaved(__('leave.adjust.saved', ['type' => $type->name, 'name' => $staff->name]));
        }
    }

    public function render(LeaveBalances $balances, CurrentSchool $current): View
    {
        $staff = $this->record();
        $year = $this->shownYear();
        $this->year = (string) $year;

        // Type id => its lines, oldest first.
        $lines = [];
        foreach (LeaveLedgerLine::query()->with('request')->where('staff_id', $staff->id)->where('leave_year', $year)
            ->orderBy('recorded_on')->orderBy('created_at')->orderBy('id')->get() as $line) {
            $lines[$line->leave_type_id][] = $line;
        }

        $sections = array_map(fn (LeaveBalance $balance): array => [
            'balance' => $balance,
            'parts' => self::parts($balance),
            'lines' => array_map(fn (LeaveLedgerLine $line): array => [
                'date' => $line->recorded_on->translatedFormat('j M Y'),
                // A line of an opening with a note is its close counted again (D27), whatever its kind and sign.
                'kind' => $line->opening_id !== null && $line->note !== null
                    ? __('leave.ledger.kind.recount')
                    : __('leave.ledger.kind.'.$line->kind->value.($line->days > 0 ? '_in' : '_out')),
                'days' => LeaveDays::number($line->days),
                'about' => $line->request === null
                    ? (string) $line->note
                    : __('leave.ledger.request_dates', ['from' => $line->request->from_date->translatedFormat('j M Y'), 'to' => $line->request->to_date->translatedFormat('j M Y')]),
            ], $lines[$balance->typeId] ?? []),
        ], $balances->for($staff->id, $year));

        $mayAdjust = $this->may(LeavePermission::BALANCE_ADJUST);
        $policies = app(LeavePolicies::class);
        $startMonth = $policies->startMonth();
        $shownYears = $policies->shownYears($this->staffId);
        $adjustYear = $this->adjustFor = $this->adjustYear();
        // On the current year's page, the year before while it may still be adjusted (review M8) and is offered for
        // this person (browser test M6), else null.
        $late = $policies->lateYear();
        $lateOpen = $adjustYear === $policies->currentYear() && in_array($late, $shownYears, true) ? $late : null;

        return view('leave::livewire.staff-balances', [
            'staff' => $staff,
            'sections' => $sections,
            'years' => LeaveYear::options($shownYears, $startMonth),
            'mayAdjust' => $mayAdjust,
            // Adjust changes the year shown, or the form is not offered (browser test M5).
            'adjustHere' => $adjustYear === $year,
            'adjustYear' => LeaveYear::name($adjustYear, $startMonth),
            'shownYear' => LeaveYear::name($year, $startMonth),
            // The last day the year shown may still be adjusted, when it is the year before (D27).
            'lateUntil' => $adjustYear === $policies->currentYear() ? null : LeaveYear::lateRecordUntil($adjustYear, $startMonth)->translatedFormat('j M Y'),
            'lateOpen' => $lateOpen === null ? null : LeaveYear::name($lateOpen, $startMonth),
            'lateOpenUntil' => $lateOpen === null ? null : LeaveYear::lateRecordUntil($lateOpen, $startMonth)->translatedFormat('j M Y'),
            'adjustTypes' => $mayAdjust ? LeaveType::query()->whereNull('archived_at')->orderBy('position')->orderBy('name')->pluck('name', 'id')->all() : [],
            'backUrl' => route('leave.balances', ['school' => $current->require(), 'year' => $year]),
        ])->title(__('leave.staff.title', ['name' => $staff->name]));
    }

    private function record(): StaffMember
    {
        return $this->loaded ??= StaffMember::query()->whereKey($this->staffId)->firstOrFail();
    }

    /** The year Adjust changes: the year shown while days may still be recorded against it (D27), else the current one. */
    private function adjustYear(): int
    {
        $policies = app(LeavePolicies::class);
        $shown = $this->shownYear();

        return $shown === $policies->lateYear() ? $shown : $policies->currentYear();
    }

    /** The year shown: the one chosen when it is offered for this person, else the current leave year. */
    private function shownYear(): int
    {
        $policies = app(LeavePolicies::class);

        return preg_match('/^\d{4}$/', $this->year) === 1 && in_array((int) $this->year, $policies->shownYears($this->staffId), true) ? (int) $this->year : $policies->currentYear();
    }

    /** @return list<array{string, string}> each part's label and days, in the order they add up */
    private static function parts(LeaveBalance $balance): array
    {
        return [
            [__('leave.staff.granted'), LeaveDays::number($balance->granted)],
            [__('leave.staff.carried_in'), LeaveDays::number($balance->carriedForward)],
            [__('leave.staff.carried_out'), LeaveDays::number($balance->carriedOut)],
            [__('leave.staff.adjusted'), LeaveDays::number($balance->adjusted)],
            [__('leave.staff.taken'), LeaveDays::number($balance->taken)],
            [__('leave.staff.lapsed'), LeaveDays::number($balance->lapsed)],
            [__('leave.staff.balance'), LeaveDays::number($balance->balance)],
            [__('leave.staff.waiting'), LeaveDays::number($balance->waiting)],
            [__('leave.staff.available'), LeaveDays::number($balance->available)],
        ];
    }
}
