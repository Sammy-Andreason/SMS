<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Livewire;

use App\Modules\Attendance\Actions\FinaliseMonth;
use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Models\MonthFinalisation;
use App\Modules\Attendance\Queries\HeldEvents;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/attendance/finalise`: finalising a month's attendance (B7; attendance.month.finalise, the principal's, checked on
 * every request). The months of the current academic year, each finalised (by whom, when), not over yet, or open with
 * a Finalise button that asks first (a confirm dialog naming the month) and then calls FinaliseMonth. A month with
 * undecided held changes says how many wait beside its button, which still finalises (S56).
 */
#[Layout('ui::layouts.school')]
class Finalise extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    /** The finalise, sent from its confirm dialog (the forms walk in ScreenPermissionsTest). */
    public const array SUBMITS = ['confirmFinalise'];

    public function boot(): void
    {
        $this->requirePermission(AttendancePermission::MONTH_FINALISE);
    }

    /** Opens the Finalise dialog for $month (Y-m). */
    public function askFinalise(string $month): void
    {
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1, 403);
        $this->ask('finalise', $month);
    }

    /** The dialog's confirm: finalises the month it was opened for; a refusal shows above the months. */
    public function confirmFinalise(): void
    {
        $this->requirePermission(AttendancePermission::MONTH_FINALISE);
        $month = $this->asked('finalise');
        if ($month === null) {
            return;
        }

        $this->stopAsking();
        if ($this->attempt(fn () => app(FinaliseMonth::class)->handle(self::first($month)))) {
            $this->showSaved(__('attendance.finalise.done', ['month' => self::first($month)->format('F Y')]));
        }
    }

    public function render(HeldEvents $held, SchoolClock $clock): View
    {
        $year = AcademicYear::current();
        $today = $clock->today()->toDateString();
        $months = [];

        if ($year !== null) {
            $finalised = MonthFinalisation::query()->get()->keyBy(fn (MonthFinalisation $row): string => $row->month->format('Y-m'));
            $names = User::query()->whereKey($finalised->pluck('finalised_by_user_id')->unique()->values()->all())->get(['id', 'display_name'])
                ->mapWithKeys(fn (User $user): array => [$user->id => (string) $user->display_name]);
            $waiting = $held->countByMonth();

            $month = CarbonImmutable::parse($year->starts_on->toDateString())->startOfMonth();
            $last = CarbonImmutable::parse($year->ends_on->toDateString())->startOfMonth();
            for (; $month->lessThanOrEqualTo($last); $month = $month->addMonth()) {
                $key = $month->format('Y-m');
                $row = $finalised->get($key);
                $months[] = [
                    'key' => $key,
                    'label' => $month->format('F Y'),
                    'state' => $row !== null ? 'finalised' : ($month->endOfMonth()->toDateString() < $today ? 'open' : 'not_over'),
                    'by' => $row === null ? null : __('attendance.finalise.finalised_by', [
                        'who' => $names->get($row->finalised_by_user_id) ?? '',
                        'when' => $clock->local($row->finalised_at)->format('j M Y'),
                    ]),
                    'waiting' => $waiting[$key] ?? 0,
                ];
            }
        }

        return view('attendance::livewire.finalise', [
            'year' => $year?->name,
            'months' => $months,
            'askedMonth' => $this->asking === 'finalise' ? self::first($this->askingAbout)->format('F Y') : null,
        ])->title(__('attendance.finalise.title'));
    }

    /** The first day of $month (Y-m). */
    private static function first(string $month): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month) ?: throw new \LogicException("Not a month: [{$month}].");
    }
}
