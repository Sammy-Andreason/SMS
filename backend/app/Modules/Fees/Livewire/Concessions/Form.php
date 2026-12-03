<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Concessions;

use App\Modules\Fees\Actions\ProposeConcession;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Queries\FeeMonths;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\Options;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/concessions/create` (design 7.1, D11): proposes a concession for a student of the current academic year
 * (`?enrolment=` picks one), on Tuition unless another head is chosen, as a percent or an amount a month, from a fee
 * month and optionally to one, with its reason. ProposeConcession submits it for the principal.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The People enrolment: a choice the browser sends, looked up in the year's enrolments on save. */
    #[Url]
    public string $enrolment = '';

    public string $type = '';

    public string $head = '';

    public string $method = 'percent';

    /** The percent, as typed (25 is a quarter). */
    public string $percent = '';

    /** The amount a month, in ngultrum as typed. */
    public string $amount = '';

    public string $fromMonth = '';

    public string $toMonth = '';

    public string $reason = '';

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::CONCESSION_MANAGE);
        $this->head = FeeHead::query()->live()->where('code', 'TUI')->first()->id ?? '';
    }

    public function save(): void
    {
        $this->requirePermission(FeesPermission::CONCESSION_MANAGE);

        $saved = $this->handleFieldErrors(function (): FeeConcession {
            $enrolment = $this->enrolments()->firstWhere('id', $this->enrolment) ?? throw new FieldError('enrolment', 'fees.concessions.choose_student');
            $type = Str::isUuid($this->type) ? FeeConcessionType::query()->find($this->type) : null;
            $head = Str::isUuid($this->head) ? FeeHead::query()->find($this->head) : null;
            $method = ConcessionMethod::tryFrom($this->method) ?? throw new FieldError('method', 'fees.concessions.choose_method');
            $percent = $method === ConcessionMethod::Percent ? self::rate($this->percent) : null;

            return app(ProposeConcession::class)->handle(
                $enrolment,
                $type ?? throw new FieldError('type', 'fees.concessions.choose_type'),
                $head ?? throw new FieldError('head', 'fees.concessions.choose_head'),
                $method,
                $percent,
                $method === ConcessionMethod::FixedPerMonth ? $this->money('amount') : null,
                self::month($this->fromMonth, 'from_month') ?? throw new FieldError('from_month', 'fees.concessions.choose_month'),
                self::month($this->toMonth, 'to_month'),
                $this->reason,
            );
        }, fields: ['rate' => 'percent', 'fee_concession_type_id' => 'type', 'fee_head_id' => 'head', 'enrolment' => 'enrolment', 'calendar' => 'enrolment']);

        if ($saved !== null) {
            $this->finishSave(__('fees.concessions.proposed'), 'fees.concessions');
        }
    }

    public function render(): View
    {
        $year = $this->year();
        $enrolments = [];
        foreach ($this->enrolments() as $row) {
            $enrolments[$row->id] = $row->student->fullName().' · '.$row->student->admission_no;
        }
        asort($enrolments);

        return view('fees::livewire.concession-form', [
            'enrolmentOptions' => $enrolments,
            'typeOptions' => FeeConcessionType::query()->live()->orderBy('name')->pluck('name', 'id')->all(),
            'headOptions' => FeeHead::query()->live()->where('basis', '!=', FeeBasis::AdHoc)->orderBy('position')->pluck('name', 'id')->all(),
            'methodOptions' => Options::fromEnum(ConcessionMethod::class, 'fees.concessions.method_'),
            'months' => $year === null ? [] : MonthLabels::options(FeeMonths::forYear($year)),
            'backUrl' => route('fees.concessions', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('fees.concessions.propose'));
    }

    /** A percent as typed (above 0, up to 100, four places) as a rate of six places; anything else as typed, for the Action to refuse. */
    private static function rate(string $typed): string
    {
        $typed = trim($typed);

        return preg_match('/^\d{1,3}(?:\.\d{1,4})?$/D', $typed) === 1 && is_numeric($typed) ? bcdiv($typed, '100', 6) : $typed;
    }

    private static function month(string $value, string $field): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        return preg_match('/^\d{4}-\d{2}-01$/D', $value) === 1 ? CarbonImmutable::parse($value) : throw new FieldError($field, 'fees.enrolment.not_first_of_month');
    }

    /** The year the student is chosen from: the current one, else the latest not closed. */
    private function year(): ?AcademicYear
    {
        return AcademicYear::query()->where('status', AcademicYearStatus::Current)->first()
            ?? AcademicYear::query()->open()->orderByDesc('starts_on')->first();
    }

    /** @return Collection<int, Enrolment> */
    private function enrolments(): Collection
    {
        $year = $this->year();

        return $year === null ? new Collection
            : Enrolment::query()->where('academic_year_id', $year->id)->where('status', '!=', EnrolmentStatus::Void)->with('student')->get();
    }
}
