<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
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
 * The allergy badge (from has_allergy_note; nothing is decrypted) shows to every viewer (O25). Nothing here says
 * whether anyone has a login (StudentRecordFields).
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

    /** This request's resolved year (resolvedYear()), until the year changes. */
    private ?AcademicYear $resolved = null;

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
        $yearId = $this->resolvedYear()?->id;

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
        $yearId = $this->resolvedYear()?->id;

        $columns = [
            Column::make('admission_no', 'people.students.admission_no')->sortable()->searchable(),
            Column::make('first_name', 'people.students.name')->sortable()->searchable('last_name')
                ->format(fn (Student $row): string => $row->fullName())
                ->link(fn (Student $row): string => route('people.students.show', ['school' => $school, 'student' => $row])),
        ];

        // Not enrolled in the year: no class or section to show, or to sort on.
        if (! $this->notEnrolled()) {
            $columns = [...$columns, ...$this->placementColumns($yearId)];
        }

        $columns[] = Column::make('health', 'people.students.health')
            ->format(fn (Student $row): string => $row->hasAllergyNote() ? (string) __('people.students.allergy') : '')
            ->badge(fn (Student $row): ?string => $row->hasAllergyNote() ? 'warn' : null);

        $columns[] = Column::make('status', 'people.students.status_col')
            // A leaving day recorded in advance shows beside the status (the year's enrolments are loaded above).
            ->format(fn (Student $row): string => $row->relationLoaded('enrolments') && ($leaving = $row->leavingOn()) !== null
                ? (string) __('people.students.status.leaving', ['day' => $leaving->translatedFormat(Column::DATE_FORMAT)])
                : (string) __('people.students.status.'.$row->status->value))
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

        $yearId = $this->resolvedYear()?->id;
        $on = $this->referenceDate();

        return [
            SelectFilter::make(
                'class',
                'people.students.class',
                fn (): array => SchoolClass::filterOptions(),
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

        return view('people::livewire.student-list', [
            'table' => $table,
            'years' => AcademicYear::pickerOptions(),
            'enrolmentChoices' => ['' => __('people.students.enrolled'), self::NOT_ENROLLED => __('people.students.not_enrolled')],
            'addUrl' => $this->addUrlFor('people.student.manage', 'people.students.create'),
            'importUrl' => $this->addUrlFor('people.student.import', 'people.students.import'),
        ])->title(__('people.students.title'));
    }

    /**
     * Narrows an enrolment query to the year's enrolments that are not void; with no year (the school has none),
     * to none.
     *
     * @template TQuery of Builder<covariant \Illuminate\Database\Eloquent\Model>|HasMany<Enrolment, Student>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private static function ofYear(Builder|HasMany $query, ?string $yearId): Builder|HasMany
    {
        if ($yearId === null) {
            $query->whereIn('enrolments.academic_year_id', []);

            return $query;
        }

        $query->where('enrolments.academic_year_id', $yearId)->where('enrolments.status', '!=', EnrolmentStatus::Void);

        return $query;
    }

    /**
     * The class (sorted by the class's position, M9) and the section in the year.
     *
     * @return list<Column>
     */
    private function placementColumns(?string $yearId): array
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

        return $row->enrolments->first()?->placements->first(fn (EnrolmentPlacement $p): bool => $p->covers($on));
    }

    /** Today, kept within the year shown: a past year shows where students ended it, a coming year where they start. */
    private function referenceDate(): string
    {
        $today = app(SchoolClock::class)->today()->toDateString();
        $year = $this->resolvedYear();

        return $year === null ? $today : $year->clamp($today);
    }

    private function resolvedYear(): ?AcademicYear
    {
        return $this->resolved ??= AcademicYear::resolve($this->year);
    }

    /** @return array<string, string> section id => "class · section", the year's sections that are not void */
    private static function sectionOptions(?string $yearId): array
    {
        if ($yearId === null) {
            return [];
        }

        return Section::query()->where('academic_year_id', $yearId)->where('status', SectionStatus::Active)->with('schoolClass')->inClassOrder()->get()
            ->mapWithKeys(fn (Section $section): array => [$section->id => $section->label()])
            ->all();
    }
}
