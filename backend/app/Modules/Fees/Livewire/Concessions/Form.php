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
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\FeeMonths;
use App\Modules\Fees\Queries\FeeSetupRows;
use App\Modules\Fees\Support\DiscountRate;
use App\Modules\Fees\Support\FeesTemplate;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\Options;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/concessions/create` (design 7.1, D11): proposes a concession for a student of the current academic year
 * (`?enrolment=` picks one), on the template's head (Tuition) unless another is chosen, as a percent or an amount a
 * month, from a fee month and optionally to one, with its reason. ProposeConcession submits it for the principal.
 * When the first month is not the first month of one of the student's instalments, the form says the concession
 * waits for the next instalment (C6 review ruling: it applies to a charge whose first month it is in force for).
 *
 * @property-read AcademicYear|null $year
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
        $this->head = FeeHead::query()->live()->where('code', FeesTemplate::rows()['concession_head'])->first()->id ?? '';
    }

    public function save(): void
    {
        $this->requirePermission(FeesPermission::CONCESSION_MANAGE);

        $saved = $this->handleFieldErrors(function (): FeeConcession {
            $enrolment = $this->chosenEnrolment() ?? throw new FieldError('enrolment', 'fees.concessions.choose_student');
            $method = FieldInput::enum($this->method, ConcessionMethod::class, new FieldError('method', 'fees.concessions.choose_method'));
            // A percent it cannot read goes to the Action as typed, which refuses it under the field.
            $rate = $method === ConcessionMethod::Percent ? (DiscountRate::fromPercent($this->percent, toHundred: true) ?? $this->percent) : null;

            return app(ProposeConcession::class)->handle(
                $enrolment,
                self::find(FeeConcessionType::query(), $this->type) ?? throw new FieldError('type', 'fees.concessions.choose_type'),
                self::find(FeeHead::query(), $this->head) ?? throw new FieldError('head', 'fees.concessions.choose_head'),
                $method,
                $rate,
                $method === ConcessionMethod::FixedPerMonth ? $this->money('amount') : null,
                self::month($this->fromMonth, 'from_month') ?? throw new FieldError('from_month', 'fees.concessions.choose_month'),
                self::month($this->toMonth, 'to_month'),
                $this->reason,
            );
        }, fields: ['rate' => 'percent', 'fee_concession_type_id' => 'type', 'fee_head_id' => 'head', 'calendar' => 'enrolment']);

        if ($saved !== null) {
            $this->finishSave(__('fees.concessions.proposed'), 'fees.concessions');
        }
    }

    public function render(): View
    {
        $year = $this->year;
        $enrolments = [];
        foreach ($this->enrolments()->with('student')->get() as $row) {
            $enrolments[$row->id] = $row->student->fullName().' · '.$row->student->admission_no;
        }
        asort($enrolments);

        return view('fees::livewire.concession-form', [
            'enrolmentOptions' => $enrolments,
            'typeOptions' => FeeConcessionType::query()->live()->orderBy('name')->pluck('name', 'id')->all(),
            'headOptions' => FeeHead::query()->live()->where('basis', '!=', FeeBasis::AdHoc)->orderBy('position')->pluck('name', 'id')->all(),
            'methodOptions' => Options::fromEnum(ConcessionMethod::class, 'fees.concessions.method_'),
            'months' => $year === null ? [] : MonthLabels::options(FeeMonths::forYear($year)),
            'instalmentNote' => $this->instalmentNote(),
            'backUrl' => route('fees.concessions', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('fees.concessions.propose'));
    }

    /**
     * When the chosen first month falls inside one of the student's instalments rather than at its start: the note
     * that the concession applies from the next one (a charge carries a concession in force for its first month).
     */
    private function instalmentNote(): ?string
    {
        $enrolment = $this->chosenEnrolment();
        $from = self::isFirstOfMonth($this->fromMonth) ? CarbonImmutable::parse($this->fromMonth) : null;
        if ($enrolment === null || $from === null) {
            return null;
        }
        $enrolment->load(['student', 'academicYear']);
        $plan = FeeSetupRows::rows([$enrolment])[$enrolment->id]['fees']->planAt($from);
        foreach (DuesContext::calendarRows($enrolment->academic_year_id, lock: false) as $row) {
            if ($row->plan === $plan && ! $row->coversFrom->greaterThan($from) && ! $row->coversTo->lessThan($from) && ! $row->coversFrom->equalTo($from)) {
                return (string) __('fees.concessions.mid_instalment', ['plan' => __('fees.plan.'.$plan->value), 'start' => MonthLabels::month($row->coversFrom), 'month' => MonthLabels::month($from)]);
            }
        }

        return null;
    }

    /**
     * The model of $query whose id is $id, a choice the browser sent; null for none or not a uuid.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel|null
     */
    private static function find(Builder $query, string $id): ?Model
    {
        return Str::isUuid($id) ? $query->find($id) : null;
    }

    /** A month the browser sent (`Y-m-01`, a real date), or null for none; anything else is refused under $field. */
    private static function month(string $value, string $field): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        return self::isFirstOfMonth($value) ? CarbonImmutable::parse($value) : throw new FieldError($field, 'fees.enrolment.not_first_of_month');
    }

    /** Whether the browser sent a real first of month (`Y-m-01`). */
    private static function isFirstOfMonth(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-01$/D', $value) === 1 && FieldInput::isDate($value);
    }

    /** The year the student is chosen from: the current one, else the latest not closed (once per request). */
    #[Computed]
    public function year(): ?AcademicYear
    {
        return AcademicYear::query()->where('status', AcademicYearStatus::Current)->first()
            ?? AcademicYear::query()->open()->orderByDesc('starts_on')->first();
    }

    /** @return Builder<Enrolment> the year's enrolments not void */
    private function enrolments(): Builder
    {
        $query = Enrolment::query()->where('status', '!=', EnrolmentStatus::Void);

        return $this->year === null ? $query->whereKey([]) : $query->where('academic_year_id', $this->year->id);
    }

    private function chosenEnrolment(): ?Enrolment
    {
        return self::find($this->enrolments(), $this->enrolment);
    }
}
