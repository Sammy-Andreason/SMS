<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Concessions;

use App\Modules\Fees\Actions\EndConcession;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Queries\FeeMonths;
use App\Modules\Fees\Support\ConcessionLabel;
use App\Modules\Fees\Support\MonthLabels;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/fees/concessions/{concession}/end` (C6 fix round 1, the End action of the concessions list): ends an approved
 * concession through EndConcession, with its last month (one of its own months) or, while no charge carries it,
 * before it starts (it then never applies), and a reason. A concession that is not approved is shown with no form.
 */
#[Layout('ui::layouts.school')]
class End extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The choice "before it starts": the concession never applies. */
    public const string BEFORE_START = 'before_start';

    #[Locked]
    public string $concessionId = '';

    public string $lastMonth = '';

    public string $reason = '';

    public function mount(FeeConcession $concession): void
    {
        $this->requirePermission(FeesPermission::CONCESSION_MANAGE);
        $this->concessionId = $concession->id;
    }

    public function save(): void
    {
        $this->requirePermission(FeesPermission::CONCESSION_MANAGE);
        $concession = $this->concession();

        $ended = $this->handleFieldErrors(function () use ($concession): FeeConcession {
            $months = $this->months($concession);
            $last = match (true) {
                $this->lastMonth === self::BEFORE_START => null,
                isset($months[$this->lastMonth]) => CarbonImmutable::parse($this->lastMonth),
                default => throw new FieldError('to_month', 'fees.concessions.choose_last_month'),
            };

            return app(EndConcession::class)->handle($concession, $last, $this->reason);
        }, fields: ['to_month' => 'lastMonth']);

        if ($ended !== null) {
            $this->finishSave(__('fees.concessions.ended', ['concession' => ConcessionLabel::of($ended->load(['type', 'head']))]), 'fees.concessions');
        }
    }

    public function render(): View
    {
        $concession = $this->concession();

        return view('fees::livewire.concession-end', [
            'concession' => $concession,
            'label' => ConcessionLabel::of($concession),
            'student' => $concession->feeEnrolment->enrolment->student->fullName(),
            'endable' => $concession->status === ConcessionStatus::Approved,
            // "Before it starts" only while no charge carries it (EndConcession refuses it after).
            'monthOptions' => [...($concession->hasBeenApplied() ? [] : [self::BEFORE_START => __('fees.concessions.before_start')]), ...$this->months($concession)],
            'backUrl' => route('fees.concessions', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('fees.concessions.end'));
    }

    private function concession(): FeeConcession
    {
        return FeeConcession::query()->with(['type', 'head', 'feeEnrolment.enrolment.student', 'feeEnrolment.enrolment.academicYear'])->findOrFail($this->concessionId);
    }

    /**
     * The concession's own months, as the last month to choose: from its first to its end, or to the year's last fee
     * month when it has none.
     *
     * @return array<string, string> `Y-m-d` => "April 2026"
     */
    private function months(FeeConcession $concession): array
    {
        $months = array_filter(FeeMonths::forYear($concession->feeEnrolment->enrolment->academicYear), fn (CarbonImmutable $month): bool => ! $month->lessThan($concession->from_month)
            && ($concession->to_month === null || ! $month->greaterThan($concession->to_month)));

        return MonthLabels::options(array_values($months));
    }
}
