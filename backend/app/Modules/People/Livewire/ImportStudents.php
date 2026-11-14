<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire;

use App\Modules\People\Actions\ConfirmStudentImport;
use App\Modules\People\Actions\StartStudentImport;
use App\Modules\People\Import\ImportTemplate;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `/students/import` (Task 16): download the template, upload a filled-in .xlsx (StartStudentImport), watch it
 * being checked (wire:poll while a job works on it), read the errors by row, and, only when there are none, import
 * the students behind a confirm (ConfirmStudentImport). people.student.import, re-checked on every request (boot).
 * The import shown is the one this page uploaded ($importId, locked): another import is never reached from here.
 *
 * Action names avoid Livewire's own `$wire` aliases (upload, commit, call, set, ...): `wire:submit="upload"` would
 * run Livewire's file-upload helper instead of the method.
 *
 * The errors table is the kit's table markup, not WithDataTable: the errors are one jsonb map on the import (row =>
 * messages), not rows of a table the kit's cursor paging can read. The first ERRORS_SHOWN rows are listed.
 */
#[Layout('ui::layouts.school')]
class ImportStudents extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    public const string PERMISSION = 'people.student.import';

    /** The rows with errors listed on the page. */
    public const int ERRORS_SHOWN = 200;

    public ?TemporaryUploadedFile $file = null;

    /** The import this page uploaded. Set only by checkFile(). */
    #[Locked]
    public ?string $importId = null;

    /** Whether the import's confirm dialog is open. Set only by askCommit(). */
    #[Locked]
    public bool $confirming = false;

    public function boot(): void
    {
        $this->requirePermission(self::PERMISSION);
    }

    public function checkFile(): void
    {
        $file = $this->file;
        $this->file = null;

        if ($file === null) {
            $this->resetErrorBag();
            $this->addError('file', __('people.import.file_required'));

            return;
        }

        $import = $this->handleFieldErrors(fn () => app(StartStudentImport::class)->handle($file, (string) Auth::id()));

        if ($import !== null) {
            $this->importId = $import->id;
            $this->confirming = false;
        }
    }

    public function askCommit(): void
    {
        $this->confirming = $this->import()?->isReady() === true;
    }

    public function cancelCommit(): void
    {
        $this->confirming = false;
    }

    public function confirmImport(): void
    {
        $this->confirming = false;
        $import = $this->import();

        if ($import !== null) {
            $this->handleFieldErrors(fn () => app(ConfirmStudentImport::class)->handle($import));
        }
    }

    public function downloadTemplate(): StreamedResponse
    {
        return ImportTemplate::download();
    }

    private function import(): ?StudentImport
    {
        return $this->importId === null ? null : StudentImport::query()->find($this->importId);
    }

    public function render(): View
    {
        $import = $this->import();
        $errors = $import === null ? [] : $import->errors;
        ksort($errors);

        return view('people::livewire.import-students', [
            'import' => $import,
            'working' => $import?->status->inProgress() === true,
            'failed' => $import?->status === StudentImportStatus::Failed,
            'ready' => $import?->isReady() === true,
            'committed' => $import?->status === StudentImportStatus::Committed,
            'students' => $import === null ? 0 : (int) ($import->summary['students'] ?? 0),
            'summary' => $import === null ? [] : $import->summary,
            'errorRows' => array_slice($errors, 0, self::ERRORS_SHOWN, true),
            'moreErrors' => max(0, count($errors) - self::ERRORS_SHOWN),
        ])->title(__('people.import.title'));
    }
}
