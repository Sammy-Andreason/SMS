<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Classes;

use App\Modules\School\Actions\SaveClass;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** `/setup/classes/create` and `/setup/classes/{class}/edit`: a class's name and display order (SaveClass). */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public ?string $recordId = null;

    public string $name = '';

    public string $position = '';

    public function mount(?SchoolClass $class = null): void
    {
        $this->requirePermission('school.class.manage');

        if ($class?->exists) {
            $this->recordId = $class->id;
            $this->name = $class->name;
            $this->position = (string) $class->position;
        }
    }

    public function save(): void
    {
        $this->requirePermission('school.class.manage');
        $class = $this->recordId === null ? null : SchoolClass::query()->whereKey($this->recordId)->firstOrFail();

        $saved = $this->handleFieldErrors(fn (): SchoolClass => app(SaveClass::class)->handle([
            'name' => $this->name, 'position' => trim($this->position),
        ], $class));

        if ($saved !== null) {
            $this->finishSave(__('school.setup.classes.saved', ['name' => $saved->name]), 'school.setup.classes');
        }
    }

    public function render(): View
    {
        $title = $this->recordId === null ? __('school.setup.classes.add') : __('school.setup.classes.edit', ['name' => $this->name]);

        return view('school::livewire.class-form', [
            'title' => $title,
            'backUrl' => route('school.setup.classes', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }
}
