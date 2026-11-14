<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\JoinedSort;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/students?year=`: the students enrolled in one academic year (the current year unless `year` names another of
 * the school's), with their class, their section that year (on today's date, kept within the year), and their
 * status. Search on name and admission number; filters for class and section. `enrolment=none` lists instead the
 * students with no enrolment in that year that is not void (never enrolled, voided, not yet enrolled for it), with
 * no class or section to show, sort or filter on: so every student can be reached.
 *
 * The allergy badge shows only for students the viewer may see health information for (owner decision O21,
 * HealthAccess::viewableAmong, one query for the page). Nothing here says whether anyone has a login.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    #[Url]
    public string $year = '';

    /** '' for the students enrolled in the year; NOT_ENROLLED for those with no enrolment in it (URL state, checked). */
    #[Url]
    public string $enrolment = '';

    public const string NOT_ENROLLED = 'none';

    /** @var array{?AcademicYear}|null this request's resolved year */
    private ?array $resolved = null;

    /** @var array<string, true> the page's students whose allergy badge this viewer may see */
    private array $healthVisible = [];

    public function mount(): void
    {
        $this->year = $this->resolvedYear()->id ?? '';
        $this->enrolment = $this->notEnrolled() ? self::NOT_ENROLLED : '';
    }

    /** Enrolled or not: anything else is the enrolled list; neither class nor section applies to the other. */
    public function updatedEnrolment(): void
    {
        $this->enrolment = $this->notEnrolled() ? self::NOT_ENROLLED : '';
        unset($this->filterValues['class'], $this->filterValues['section']);
    }

    public function updatedYear(): void
    {
        $this->resolved = null;
        $this->year = $this->resolvedYear()->id ?? '';
        // The class and section filters are the year's: a section of another year would match nothing.
        unset($this->filterValues['section']);
    }

    /** @return Builder<Student> */
    protected function query(): Builder
    {
        $yearId = $this->resolvedYear()->id ?? '00000000-0000-0000-0000-000000000000';

        if ($this->notEnrolled()) {
            // No enrolment in the year that is not void: never enrolled, voided, or not yet enrolled for it.
            return Student::query()->whereDoesntHave('enrolments', fn (Builder $enrolment) => self::ofYear($enrolment, $yearId));
        }

        return Student::query()
            ->whereHas('enrolments', fn (Builder $enrolment) => self::ofYear($enrolment, $yearId))
            ->with(['enrolments' => fn (HasMany $enrolment) => self::ofYear($enrolment, $yearId)->with(['schoolClass', 'placements.section'])]);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $yearId = $this->resolvedYear()->id ?? '00000000-0000-0000-0000-000000000000';

        $columns = [
            Column::make('admission_no', 'people.students.admission_no')->sortable()->searchable(),
            Column::make('first_name', 'people.students.name')->sortable()->searchable('last_name')
                ->format(fn (Student $row): string => $row->first_name.' '.$row->last_name)
                ->link(fn (Student $row): string => route('people.students.show', ['school' => $school, 'student' => $row])),
        ];

        // Not enrolled in the year: no class or section to show, or to sort on.
        if (! $this->notEnrolled()) {
            $columns = [...$columns, ...$this->placementColumns($yearId)];
        }

        if ($this->mayHaveHealthAccess()) {
            $columns[] = Column::make('health', 'people.students.health')
                ->format(fn (Student $row): string => $this->showsAllergy($row) ? (string) __('people.students.allergy') : '')
                ->badge(fn (Student $row): ?string => $this->showsAllergy($row) ? 'warn' : null);
        }

        $columns[] = Column::make('status', 'people.students.status_col')
            ->format(fn (Student $row): string => (string) __('people.students.status.'.$row->status->value))
            ->badge(fn (Student $row): string => $row->status === StudentStatus::Active ? 'good' : 'mute');

        return $columns;
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return $this->notEnrolled() ? ['admission_no', 'asc'] : ['class', 'asc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        if ($this->notEnrolled()) {
            return [];
        }

        $yearId = $this->resolvedYear()->id ?? '00000000-0000-0000-0000-000000000000';
        $on = $this->referenceDate();

        return [
            SelectFilter::make(
                'class',
                'people.students.class',
                fn (): array => self::classOptions(),
                fn (Builder $query, string $value) => $query->whereHas('enrolments', fn (Builder $enrolment) => self::ofYear($enrolment, $yearId)->where('class_id', $value)),
            )->literalLabels(),
            SelectFilter::make(
                'section',
                'people.students.section_col',
                fn (): array => self::sectionOptions($yearId),
                fn (Builder $query, string $value) => $query->whereHas('enrolments', fn (Builder $enrolment) => self::ofYear($enrolment, $yearId)
                    ->whereIn('enrolments.id', EnrolmentPlacement::query()->coveringDate($on)->where('section_id', $value)->select('enrolment_id'))),
            )->literalLabels(),
        ];
    }

    public function render(): View
    {
        $table = $this->table();
        // One query for the page's badges, before any cell is drawn.
        $this->healthVisible = $this->mayHaveHealthAccess() ? app(HealthAccess::class)->viewableAmong(array_values(array_filter($table->rows, fn ($row): bool => $row instanceof Student))) : [];

        $years = [];
        foreach (AcademicYear::query()->orderByDesc('starts_on')->get() as $year) {
            $years[$year->id] = $year->name.' · '.__('school.setup.years.status.'.$year->status->value);
        }

        return view('people::livewire.student-list', [
            'table' => $table,
            'years' => $years,
            'enrolmentChoices' => ['' => __('people.students.enrolled'), self::NOT_ENROLLED => __('people.students.not_enrolled')],
            'addUrl' => $this->addUrlFor('people.student.manage', 'people.students.create'),
        ])->title(__('people.students.title'));
    }

    /**
     * Narrows an enrolment query to the year's enrolments that are not void.
     *
     * @template TQuery of Builder<covariant \Illuminate\Database\Eloquent\Model>|HasMany<Enrolment, Student>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private static function ofYear(Builder|HasMany $query, string $yearId): Builder|HasMany
    {
        $query->where('enrolments.academic_year_id', $yearId)->where('enrolments.status', '!=', EnrolmentStatus::Void);

        return $query;
    }

    /**
     * The class (sorted by the class's position, M9) and the section in the year.
     *
     * @return list<Column>
     */
    private function placementColumns(string $yearId): array
    {
        return [
            // By the class's place in the school's order, then the name (M9). One enrolment per student and year.
            Column::make('class', 'people.students.class')
                ->format(fn (Student $row): string => $row->enrolments->first()->schoolClass->name ?? '')
                ->sortable(JoinedSort::make(
                    'class_position',
                    fn (): Builder => self::ofYear(Enrolment::query(), $yearId)->join('classes', fn (JoinClause $join) => $join
                        ->on('classes.id', '=', 'enrolments.class_id')
                        ->on('classes.school_id', '=', 'enrolments.school_id')),
                    'enrolments.student_id',
                    'id',
                    'classes',
                    'position',
                )->then('first_name')),
            Column::make('section', 'people.students.section_col')
                ->format(fn (Student $row): string => $this->placementOf($row)?->section->name ?? ''),
        ];
    }

    private function notEnrolled(): bool
    {
        return $this->enrolment === self::NOT_ENROLLED;
    }

    /** The placement that is the student's section in the year: the one covering the reference date. */
    private function placementOf(Student $row): ?EnrolmentPlacement
    {
        $on = $this->referenceDate();

        return $row->enrolments->first()?->placements->first(fn (EnrolmentPlacement $p): bool => $p->starts_on->toDateString() <= $on && ($p->ends_on === null || $p->ends_on->toDateString() >= $on));
    }

    /** Today, kept within the year shown: a past year shows where students ended it, a coming year where they start. */
    private function referenceDate(): string
    {
        $today = app(SchoolClock::class)->today()->toDateString();
        $year = $this->resolvedYear();

        return $year === null ? $today : min(max($today, $year->starts_on->toDateString()), $year->ends_on->toDateString());
    }

    /** Whether the viewer could see health information for any student: the permission, or a staff record that may class-facilitate. */
    private function mayHaveHealthAccess(): bool
    {
        return $this->may(HealthAccess::PERMISSION) || $this->ownStaffId() !== null;
    }

    private function showsAllergy(Student $row): bool
    {
        return $row->hasAllergyNote() && isset($this->healthVisible[$row->id]);
    }

    /** The requested year if it is one of the school's (scoped query); else the current year; else the latest. */
    private function resolvedYear(): ?AcademicYear
    {
        if ($this->resolved === null) {
            $year = (Str::isUuid($this->year) ? AcademicYear::query()->whereKey($this->year)->first() : null)
                ?? AcademicYear::query()->where('status', AcademicYearStatus::Current)->first()
                ?? AcademicYear::query()->orderByDesc('starts_on')->first();
            $this->resolved = [$year];
        }

        return $this->resolved[0];
    }

    /** @return array<string, string> class id => name, in the school's order */
    private static function classOptions(): array
    {
        /** @var array<string, string> */
        return SchoolClass::query()->orderBy('position')->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, string> section id => "class · section", the year's sections that are not void */
    private static function sectionOptions(string $yearId): array
    {
        $options = [];
        $sections = Section::query()->where('academic_year_id', $yearId)->where('status', SectionStatus::Active)->with('schoolClass')->get()
            ->sortBy(fn (Section $section): string => sprintf('%08d|%s|%s', $section->schoolClass->position ?? 0, $section->schoolClass->name ?? '', $section->name));

        foreach ($sections as $section) {
            $options[$section->id] = ($section->schoolClass->name ?? '').' · '.$section->name;
        }

        return $options;
    }
}
