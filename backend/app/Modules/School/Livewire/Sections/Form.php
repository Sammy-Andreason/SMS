<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Sections;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Actions\ClosedYearSections;
use App\Modules\School\Actions\SaveSection;
use App\Modules\School\Contracts\ClassFacilitators;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/setup/sections/create` and `/setup/sections/{section}/edit`: a section's year and class (chosen once; fixed
 * from then on), its name and its class facilitator (SaveSection). The pickers offer years that are not closed,
 * classes that are not archived, and the school's staff who are not archived (ClassFacilitators).
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The Action's fields this form calls otherwise. */
    private const array FIELDS = [
        'academic_year_id' => 'year',
        'class_id' => 'schoolClass',
        'class_facilitator_staff_id' => 'facilitator',
        'section_id' => 'name',
    ];

    #[Locked]
    public ?string $recordId = null;

    public string $year = '';

    public string $schoolClass = '';

    public string $name = '';

    public string $facilitator = '';

    /** @var array<string, string>|null this request's openYears() */
    private ?array $openYears = null;

    public function mount(?Section $section = null): void
    {
        $this->requirePermission('school.class.manage');

        if ($section?->exists) {
            abort_if($section->status === SectionStatus::Void, 404);
            // Owner decision O18: a closed year's sections open for a school admin only (SaveSection refuses too).
            abort_if($section->academicYear?->status === AcademicYearStatus::Closed && ! ClosedYearSections::mayEdit(), 403);
            $this->recordId = $section->id;
            $this->year = $section->academic_year_id;
            $this->schoolClass = $section->class_id;
            $this->name = $section->name;
            $this->facilitator = $section->class_facilitator_staff_id ?? '';

            return;
        }

        // A new section starts in the year the list was showing, if it takes new sections, else the current year.
        $years = $this->openYears();
        $asked = request()->query('year');
        $current = AcademicYear::query()->where('status', AcademicYearStatus::Current)->value('id');
        $this->year = match (true) {
            is_string($asked) && array_key_exists($asked, $years) => $asked,
            is_string($current) => $current,
            default => (string) array_key_first($years),
        };
    }

    public function save(): void
    {
        $this->requirePermission('school.class.manage');
        $section = $this->recordId === null ? null : Section::query()->whereKey($this->recordId)->firstOrFail();

        $data = ['name' => $this->name, 'class_facilitator_staff_id' => $this->facilitator === '' ? null : $this->facilitator];
        if ($section === null) {
            $data += ['academic_year_id' => $this->year, 'class_id' => $this->schoolClass];
        }

        $saved = $this->handleFieldErrors(fn (): Section => app(SaveSection::class)->handle($data, $section), fields: self::FIELDS);

        if ($saved !== null) {
            $this->finishSave(__('school.setup.sections.saved', ['name' => $saved->name]), 'school.setup.sections', ['year' => $saved->academic_year_id]);
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $facilitators = app(ClassFacilitators::class)->choosable();

        // An archived staff member who is still this section's facilitator stays shown, so a save keeps them.
        if ($this->facilitator !== '' && ! array_key_exists($this->facilitator, $facilitators) && $this->recordId !== null) {
            foreach (app(ClassFacilitators::class)->namesOf([$this->facilitator]) as $id => $name) {
                $facilitators[$id] = __('school.setup.sections.archived_staff', ['name' => $name]);
            }
        }

        $section = $this->recordId === null ? null : Section::query()->with(['academicYear', 'schoolClass'])->whereKey($this->recordId)->first();

        $title = $section === null
            ? __('school.setup.sections.add')
            : __('school.setup.sections.edit', ['class' => $section->schoolClass->name ?? '', 'name' => $section->name]);

        return view('school::livewire.section-form', [
            'title' => $title,
            'fixed' => $section === null ? null : ['year' => $section->academicYear->name ?? '', 'class' => $section->schoolClass->name ?? ''],
            'years' => $this->openYears(),
            'classes' => self::openClasses(),
            'facilitators' => $facilitators,
            'backUrl' => route('school.setup.sections', ['school' => $school, 'year' => $this->year]),
        ])->title($title);
    }

    /** @return array<string, string> the school's years that take new sections (not closed), newest first */
    private function openYears(): array
    {
        /** @var array<string, string> */
        return $this->openYears ??= AcademicYear::query()->open()->orderByDesc('starts_on')->pluck('name', 'id')->all();
    }

    /** @return array<string, string> the school's classes that are not archived, in display order */
    private static function openClasses(): array
    {
        /** @var array<string, string> */
        return SchoolClass::query()->active()->orderBy('position')->orderBy('name')->pluck('name', 'id')->all();
    }
}
