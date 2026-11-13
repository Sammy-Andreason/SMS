<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\AcademicYears;

use App\Modules\School\Actions\SaveAcademicYear;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** `/setup/years/create` and `/setup/years/{year}/edit`: an academic year's name and dates (SaveAcademicYear). */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    private const array FIELDS = ['starts_on' => 'startsOn', 'ends_on' => 'endsOn'];

    #[Locked]
    public ?string $recordId = null;

    public string $name = '';

    public string $startsOn = '';

    public string $endsOn = '';

    public function mount(?AcademicYear $year = null): void
    {
        $this->requirePermission('school.year.manage');

        if ($year?->exists) {
            $this->recordId = $year->id;
            $this->name = $year->name;
            $this->startsOn = $year->starts_on->toDateString();
            $this->endsOn = $year->ends_on->toDateString();
        }
    }

    public function save(): void
    {
        $this->requirePermission('school.year.manage');
        $year = $this->recordId === null ? null : AcademicYear::query()->whereKey($this->recordId)->firstOrFail();

        $saved = $this->handleFieldErrors(fn (): AcademicYear => app(SaveAcademicYear::class)->handle([
            'name' => $this->name, 'starts_on' => $this->startsOn, 'ends_on' => $this->endsOn,
        ], $year), '', self::FIELDS);

        if ($saved !== null) {
            session()->flash('status', __('school.setup.years.saved', ['name' => $saved->name]));
            $this->redirectRoute('school.setup.years', ['school' => app(CurrentSchool::class)->require()]);
        }
    }

    public function render(): View
    {
        return view('school::livewire.year-form', [
            'title' => $this->recordId === null ? __('school.setup.years.add') : __('school.setup.years.edit', ['name' => $this->name]),
            'backUrl' => route('school.setup.years', ['school' => app(CurrentSchool::class)->require()]),
        ]);
    }
}
