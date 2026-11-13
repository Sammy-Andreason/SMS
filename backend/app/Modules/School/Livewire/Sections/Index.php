<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Sections;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Contracts\ClassFacilitators;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/setup/sections?year=`: one academic year's sections (the current year unless `year` names another of the
 * school's years), with their class and class facilitator. Voided sections are not listed (O12); Void asks for a
 * reason, which goes on the audit event.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** The year shown: URL state, so anything the client sends is checked against the school's own years. */
    #[Url]
    public string $year = '';

    /** @var array<string, string>|null staff id => name, for the page's facilitator column */
    private ?array $facilitatorNames = null;

    public function mount(): void
    {
        $this->year = $this->resolvedYear() ?? '';
    }

    public function updatedYear(): void
    {
        $this->year = $this->resolvedYear() ?? '';
        $this->cursor = null;
    }

    /** @return Builder<Section> */
    protected function query(): Builder
    {
        return Section::query()->with('schoolClass')
            ->where('academic_year_id', $this->resolvedYear() ?? '00000000-0000-0000-0000-000000000000')
            ->where('status', SectionStatus::Active);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $canEdit = $this->may('school.class.manage');

        return [
            Column::make('class_id', 'school.setup.sections.class')
                ->format(fn (Section $row): string => $row->schoolClass->name ?? ''),
            Column::make('name', 'school.setup.sections.name')->sortable()->searchable()
                ->link(fn (Section $row): ?string => $canEdit ? route('school.setup.sections.edit', ['school' => $school, 'section' => $row]) : null),
            Column::make('class_facilitator_staff_id', 'school.setup.sections.facilitator')
                ->format(fn (Section $row): string => $row->class_facilitator_staff_id === null
                    ? __('school.setup.sections.not_assigned')
                    : ($this->facilitatorNames()[$row->class_facilitator_staff_id] ?? '')),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'class',
                'school.setup.sections.class',
                fn (): array => self::classOptions(),
                fn (Builder $query, string $value) => $query->where('class_id', $value),
            ),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('void', 'school.setup.sections.void')
                ->permission('school.class.manage')
                ->confirm('school.setup.sections.void_confirm', reason: true)
                ->tone('danger')
                ->handle(fn (Section $row, ?string $reason) => app(VoidSection::class)->handle($row, $reason)),
        ];
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $years = [];
        foreach (AcademicYear::query()->orderByDesc('starts_on')->get() as $year) {
            $years[$year->id] = $year->name.' · '.__('school.setup.years.status.'.$year->status->value);
        }

        return view('school::livewire.setup-list', [
            'tab' => 'sections',
            'table' => $this->table(),
            'years' => $years,
            'addUrl' => $this->may('school.class.manage') ? route('school.setup.sections.create', ['school' => $school, 'year' => $this->year]) : null,
            'addLabel' => 'school.setup.sections.add',
        ]);
    }

    /** The requested year if it is one of the school's (scoped query); else the current year; else the latest. */
    private function resolvedYear(): ?string
    {
        if (Str::isUuid($this->year) && AcademicYear::query()->whereKey($this->year)->exists()) {
            return $this->year;
        }

        $id = AcademicYear::query()->where('status', AcademicYearStatus::Current)->value('id')
            ?? AcademicYear::query()->orderByDesc('starts_on')->value('id');

        return is_string($id) ? $id : null;
    }

    /** @return array<string, string> class id => name, every class of the school (a filter, not a picker) */
    private static function classOptions(): array
    {
        /** @var array<string, string> */
        return SchoolClass::query()->orderBy('position')->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, string> */
    private function facilitatorNames(): array
    {
        if ($this->facilitatorNames === null) {
            $ids = $this->query()->whereNotNull('class_facilitator_staff_id')->distinct()->pluck('class_facilitator_staff_id')->all();
            $this->facilitatorNames = app(ClassFacilitators::class)->namesOf(array_values(array_filter($ids, is_string(...))));
        }

        return $this->facilitatorNames;
    }
}
