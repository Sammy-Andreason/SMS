<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Sections;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Actions\ClosedYearSections;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Contracts\ClassFacilitators;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\JoinedSort;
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
 * school's years), with their class and class facilitator, in the classes' order and then by name. Voided sections are not listed (O12); Void asks for a
 * reason, which goes on the audit event. A closed year's sections are read-only for anyone but a school admin (O18).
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

    /** @var array<mixed>|null the ids of this request's closed years, for a user who may not change their sections */
    private ?array $closedYears = null;

    /** @var array{?string}|null this request's resolvedYear(), until the year changes */
    private ?array $resolved = null;

    public function mount(): void
    {
        $this->year = $this->resolvedYear() ?? '';
    }

    public function updatedYear(): void
    {
        $this->resolved = null;
        $this->year = $this->resolvedYear() ?? '';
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
            // By the class's place in the school's order, then the section's name (M9).
            Column::make('class_id', 'school.setup.sections.class')
                ->format(fn (Section $row): string => $row->schoolClass->name ?? '')
                ->sortable(JoinedSort::make('class_position', fn (): Builder => SchoolClass::query(), 'classes.id', 'class_id', 'classes', 'position')->then('name')),
            Column::make('name', 'school.setup.sections.name')->sortable()->searchable()
                ->link(fn (Section $row): ?string => $canEdit && $this->mayChange($row) ? route('school.setup.sections.edit', ['school' => $school, 'section' => $row]) : null),
            Column::make('class_facilitator_staff_id', 'school.setup.sections.facilitator')
                ->format(fn (Section $row): string => $row->class_facilitator_staff_id === null
                    ? __('school.setup.sections.not_assigned')
                    : ($this->facilitatorNames()[$row->class_facilitator_staff_id] ?? '')),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['class_id', 'asc'];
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
                // The options are the classes' own names: text, not translation keys.
            )->literalLabels(),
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
                ->visible(fn (Section $row): bool => $this->mayChange($row))
                ->handle(fn (Section $row, ?string $reason) => app(VoidSection::class)->handle($row, $reason)),
        ];
    }

    public function render(): View
    {
        $years = [];
        foreach (AcademicYear::query()->orderByDesc('starts_on')->get() as $year) {
            $years[$year->id] = $year->name.' · '.__('school.setup.years.status.'.$year->status->value);
        }

        return view('school::livewire.setup-list', [
            'tab' => 'sections',
            'table' => $this->table(),
            'years' => $years,
            'addUrl' => $this->addUrlFor('school.class.manage', 'school.setup.sections.create', ['year' => $this->year]),
            'addLabel' => 'school.setup.sections.add',
        ])->title(__('school.setup.tabs.sections'));
    }

    /**
     * Whether the user may change or void this row at all: a closed year's sections are the school admin's alone
     * (owner decision O18). The Actions refuse it too; this keeps the link and the button off the row.
     */
    private function mayChange(Section $row): bool
    {
        $this->closedYears ??= ClosedYearSections::mayEdit()
            ? []
            : AcademicYear::query()->where('status', AcademicYearStatus::Closed)->pluck('id')->all();

        return ! in_array($row->academic_year_id, $this->closedYears, true);
    }

    /** The requested year if it is one of the school's (scoped query); else the current year; else the latest. */
    private function resolvedYear(): ?string
    {
        if ($this->resolved === null) {
            $id = Str::isUuid($this->year) && AcademicYear::query()->whereKey($this->year)->exists()
                ? $this->year
                : AcademicYear::query()->where('status', AcademicYearStatus::Current)->value('id')
                    ?? AcademicYear::query()->orderByDesc('starts_on')->value('id');
            $this->resolved = [is_string($id) ? $id : null];
        }

        return $this->resolved[0];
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
