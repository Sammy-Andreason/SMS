<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Staff;

use App\Modules\People\Actions\AddStaffDocument;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffDocument;
use App\Modules\People\StaffDocumentKind;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * `/staff/{staff}/documents/new`: adds a document to a staff member's record (AddStaffDocument, P4): its kind, a title,
 * an optional expiry and the file (a PDF or a picture; FileStore sniffs it). people.staff.view and people.staff.private
 * (ruling T94: the form is reached from the staff page, and goes back to it on save), checked on every request.
 */
#[Layout('ui::layouts.school')]
class DocumentForm extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['expires_on' => 'expiresOn'];

    #[Locked]
    public string $recordId = '';

    public string $kind = '';

    public string $title = '';

    public string $expiresOn = '';

    /** The file, while it is being chosen. */
    public ?TemporaryUploadedFile $file = null;

    /** This request's staff row (not state). */
    private ?Staff $loaded = null;

    public function boot(): void
    {
        // Every request, not only the first: the access is resolved per request.
        $this->requirePermission('people.staff.view');
        $this->requirePermission('people.staff.private');
    }

    public function mount(Staff $staff): void
    {
        $this->recordId = $staff->id;
        $this->loaded = $staff;
    }

    public function save(): void
    {
        $staff = $this->record();

        $saved = $this->handleFieldErrors(fn (): StaffDocument => app(AddStaffDocument::class)->handle(
            $staff,
            $this->file ?? throw new FieldError('file', 'people.staff.document.file_required'),
            ['kind' => $this->kind, 'title' => $this->title, 'expires_on' => $this->expiresOn],
        ), fields: self::FIELDS);

        if ($saved !== null) {
            $this->file = null;
            $this->finishSave(__('people.staff.document.saved', ['name' => $staff->name]), 'people.staff.show', ['staff' => $staff]);
        }
    }

    private function record(): Staff
    {
        return $this->loaded ??= Staff::query()->whereKey($this->recordId)->firstOrFail();
    }

    public function render(): View
    {
        $staff = $this->record();
        $title = __('people.staff.document.add_for', ['name' => $staff->name]);

        return view('people::livewire.staff-document-form', [
            'heading' => $title,
            'kinds' => StaffDocumentKind::options(),
            'backUrl' => route('people.staff.show', ['school' => app(CurrentSchool::class)->require(), 'staff' => $staff]),
        ])->title($title);
    }
}
