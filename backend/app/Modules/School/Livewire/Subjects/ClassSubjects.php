<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Subjects;

use App\Modules\School\Actions\SyncClassSubjects;
use App\Modules\School\Models\ClassSubject;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Subject;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/setup/classes/{class}/subjects`: which subjects a class is taught (SyncClassSubjects). The picker offers the
 * subjects that are not archived; one the class already had before it was archived stays on the class (it is not
 * offered, so it cannot be removed by accident or added again).
 */
#[Layout('ui::layouts.school')]
class ClassSubjects extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $recordId = '';

    /** @var array<mixed> the chosen subject ids, as the client sent them (filtered on save, checked by the Action) */
    public array $subjects = [];

    /** @var array<string, string>|null this request's options() */
    private ?array $options = null;

    /** @var list<string>|null this request's assigned() */
    private ?array $assigned = null;

    /** This request's class (its name is the title). */
    private ?SchoolClass $class = null;

    public function mount(SchoolClass $class): void
    {
        $this->requirePermission('school.subject.manage');

        $this->recordId = $class->id;
        $offered = $this->options();
        $this->subjects = array_values(array_filter($this->assigned(), fn (string $id): bool => array_key_exists($id, $offered)));
    }

    public function save(): void
    {
        $this->requirePermission('school.subject.manage');
        $class = $this->schoolClass();

        $offered = $this->options();
        $kept = array_values(array_filter($this->assigned(), fn (string $id): bool => ! array_key_exists($id, $offered)));
        // Only what this screen offered: anything else the client sends (an archived subject's id) is dropped.
        $chosen = array_values(array_filter($this->subjects, fn (mixed $id): bool => is_string($id) && array_key_exists($id, $offered)));

        $done = $this->handleFieldErrors(function () use ($class, $chosen, $kept): true {
            app(SyncClassSubjects::class)->handle($class, [...$chosen, ...$kept]);

            return true;
        });

        if ($done === true) {
            $this->finishSave(__('school.setup.class_subjects.saved', ['class' => $class->name]), 'school.setup.classes');
        }
    }

    public function render(): View
    {
        $class = $this->schoolClass();

        $title = __('school.setup.class_subjects.title', ['class' => $class->name]);

        return view('school::livewire.class-subjects', [
            'title' => $title,
            'options' => $this->options(),
            'backUrl' => route('school.setup.classes', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->class ??= SchoolClass::query()->whereKey($this->recordId)->firstOrFail();
    }

    /** @return array<string, string> subject id => name, the school's subjects that are not archived */
    private function options(): array
    {
        /** @var array<string, string> */
        return $this->options ??= Subject::query()->active()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return list<string> the subjects the class is taught now */
    private function assigned(): array
    {
        /** @var list<string> */
        return $this->assigned ??= ClassSubject::query()->where('class_id', $this->recordId)->pluck('subject_id')->all();
    }
}
