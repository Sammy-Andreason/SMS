<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\FeeStatusLevel;
use App\Modules\Fees\Queries\FeeStatus as FeeStatusQuery;
use App\Modules\Fees\Queries\FeeStatusFilter;
use App\Modules\Fees\Reports\FeeStatusReport;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithExport;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/status` (design 7.1; C12): fee status, school → class → section → student (Queries\FeeStatus, one grouped
 * read per level): charged, concessions, write-offs, paid, outstanding, overdue and advance (the books' figure, with
 * what the students may still use beside it when it differs), filtered by year, status and plan; a class row opens
 * its sections, a section row its students, a student row their fees page (with their statement). Export (the
 * level on screen, FeeStatusReport). Read only: nothing here writes. fees.status.view (D33: no facilitator).
 */
#[Layout('ui::layouts.school')]
class FeeStatus extends Component
{
    use RequiresPermission, WithExport;

    /** The year, class and section ids chosen (the browser's: FeeStatusFilter::from() checks them). */
    #[Url]
    public string $year = '';

    #[Url]
    public string $class = '';

    #[Url]
    public string $section = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $plan = '';

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::STATUS_VIEW);
    }

    /** Opens a row: a class of the school's at the school level, a section of the class at the class level. */
    public function drill(string $id): void
    {
        $filter = $this->filter();
        if ($filter === null || ! Str::isUuid($id)) {
            return;
        }
        $level = FeeStatusQuery::level($filter);
        if ($level === FeeStatusLevel::School && SchoolClass::query()->whereKey($id)->exists()) {
            $this->class = $id;
        } elseif ($level === FeeStatusLevel::SchoolClass && Section::query()->whereKey($id)->where('class_id', $filter->classId)->where('academic_year_id', $filter->yearId)->exists()) {
            $this->section = $id;
        }
    }

    /** Back up one level. */
    public function up(): void
    {
        if ($this->section !== '') {
            $this->section = '';
        } else {
            $this->class = '';
        }
    }

    public function updatedYear(): void
    {
        $this->class = '';
        $this->section = '';
    }

    protected function report(): Report
    {
        return app(ReportRegistry::class)->get(FeeStatusReport::KEY);
    }

    /** @return array<string, string|null> */
    protected function reportParams(): array
    {
        return $this->filter()?->params() ?? [];
    }

    /** This request's filter, checked once (simplify #4). */
    private ?FeeStatusFilter $checked = null;

    private function filter(): ?FeeStatusFilter
    {
        return $this->checked ??= FeeStatusFilter::from(['year' => $this->year, 'class' => $this->class, 'section' => $this->section, 'status' => $this->status, 'plan' => $this->plan]);
    }

    public function render(): View
    {
        $this->checked = null;
        $filter = $this->filter();
        // What the screen shows is what was checked: an id of another school or year is dropped.
        $this->year = $filter === null ? '' : $filter->yearId;
        $this->class = $filter === null ? '' : (string) $filter->classId;
        $this->section = $filter === null ? '' : (string) $filter->sectionId;
        $this->status = $filter === null ? '' : (string) $filter->status;
        $this->plan = $filter === null ? '' : (string) $filter->plan;
        $table = $filter === null ? null : FeeStatusQuery::table($filter);
        $school = app(CurrentSchool::class)->require();

        $plans = [];
        foreach (FeePlan::cases() as $plan) {
            $plans[$plan->value] = (string) __('fees.plan.'.$plan->value);
        }
        $statuses = [];
        foreach (FeeStatusFilter::STATUSES as $status) {
            $statuses[$status] = (string) __('fees.status.filter.'.$status);
        }

        return view('fees::livewire.fee-status', [
            'table' => $table,
            'school' => $school,
            'years' => AcademicYear::pickerOptions(),
            'plans' => $plans,
            'statuses' => $statuses,
            'className' => $filter?->schoolClass()?->name,
            'sectionName' => $filter?->section()?->label(),
            'yearName' => $filter?->year()->name,
            'export' => $table === null ? null : $this->exportState(),
            'columns' => array_values(array_filter(FeeStatusReport::figureColumns(), fn (Column $column): bool => $column->key !== 'advance_usable')),
        ])->title(__('fees.status.title'));
    }
}
