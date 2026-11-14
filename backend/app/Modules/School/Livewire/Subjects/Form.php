<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Subjects;

use App\Modules\School\Actions\SaveSubject;
use App\Modules\School\Models\Subject;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** `/setup/subjects/create` and `/setup/subjects/{subject}/edit`: a subject's name and code (SaveSubject). */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public ?string $recordId = null;

    public string $name = '';

    public string $code = '';

    public function mount(?Subject $subject = null): void
    {
        $this->requirePermission('school.subject.manage');

        if ($subject?->exists) {
            $this->recordId = $subject->id;
            $this->name = $subject->name;
            $this->code = $subject->code ?? '';
        }
    }

    public function save(): void
    {
        $this->requirePermission('school.subject.manage');
        $subject = $this->recordId === null ? null : Subject::query()->whereKey($this->recordId)->firstOrFail();

        $saved = $this->handleFieldErrors(fn (): Subject => app(SaveSubject::class)->handle([
            'name' => $this->name, 'code' => $this->code,
        ], $subject));

        if ($saved !== null) {
            $this->finishSave(__('school.setup.subjects.saved', ['name' => $saved->name]), 'school.setup.subjects');
        }
    }

    public function render(): View
    {
        $title = $this->recordId === null ? __('school.setup.subjects.add') : __('school.setup.subjects.edit', ['name' => $this->name]);

        return view('school::livewire.subject-form', [
            'title' => $title,
            'backUrl' => route('school.setup.subjects', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }
}
