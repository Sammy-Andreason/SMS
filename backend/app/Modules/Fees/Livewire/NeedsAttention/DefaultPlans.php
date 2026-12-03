<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\NeedsAttention;

use App\Modules\Fees\Queries\NeedsAttention as Worklist;
use App\Modules\People\Models\Enrolment;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/attention/plan` (design 7.1; C11): Needs attention, the current year's students still on the default plan
 * (Queries\NeedsAttention::defaultPlans()), each with Set plan: Fee setup by class for the student's section.
 */
#[Layout('ui::layouts.school')]
class DefaultPlans extends Component
{
    use RequiresPermission, WithDataTable, WorklistTab;

    /** @return Builder<Enrolment> */
    protected function query(): Builder
    {
        return Worklist::defaultPlans()->with('student', 'schoolClass', 'currentPlacement');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            self::studentColumn(fn (Enrolment $row): string => $row->student->fullName(), fn (Enrolment $row): string => $row->student_id),
            Column::make('class', 'fees.attention.class')->format(fn (Enrolment $row): string => $row->schoolClass->name ?? ''),
            Column::make('plan', 'fees.attention.set_plan')->format(fn (): string => (string) __('fees.attention.set_plan_link'))
                ->link(fn (Enrolment $row): string => route('fees.setup', ['school' => $school, 'year' => $row->academic_year_id, 'section' => $row->currentPlacement?->section_id])),
        ];
    }

    public function render(): View
    {
        return $this->worklist('plan');
    }
}
