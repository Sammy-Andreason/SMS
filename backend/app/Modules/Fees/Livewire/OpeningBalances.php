<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\ConfirmOpeningImport;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\StartOpeningImport;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Import\OpeningSheetReader;
use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\Queries\OpeningBalances as OpeningEntries;
use App\Modules\Fees\Support\OpeningBalancesLock;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `/fees/opening` (design 7.1, 3.16; C15): each student's opening balance, typed one at a time (arrears with their
 * original due date, or a credit; a leaver ticked "left before fees started, not billed"), or imported from Excel
 * (the template, the upload, the check by row, then Import behind a confirm, as the student import), and the entries
 * made. Locked once the switch-over month is closed: the page says so and offers neither. fees.setup.manage, checked
 * on every request (boot). The import shown is the one this page uploaded ($importId, locked).
 *
 * The action names avoid Livewire's own `$wire` aliases (upload, commit).
 */
#[Layout('ui::layouts.school')]
class OpeningBalances extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** The entries and the rows with errors listed on the page. */
    public const int SHOWN = 200;

    public string $admissionNo = '';

    /** arrears or credit. */
    public string $kind = 'arrears';

    public string $amount = '';

    public string $originalDueOn = '';

    public string $description = '';

    public bool $notBilled = false;

    public ?TemporaryUploadedFile $file = null;

    #[Locked]
    public ?string $importId = null;

    #[Locked]
    public bool $confirming = false;

    public function boot(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
    }

    public function mount(): void
    {
        $this->description = (string) __('fees.opening.import.description');
    }

    public function save(): void
    {
        $saved = $this->handleFieldErrors(function (): bool {
            $studentId = OpeningEntries::studentsByAdmissionNo([trim($this->admissionNo)])[trim($this->admissionNo)] ?? throw new FieldError('admission_no', 'fees.opening.student_unknown');
            $amount = $this->money('amount');
            if ($this->kind === 'credit') {
                app(RecordOpeningCredit::class)->handle($studentId, $amount, null, $this->notBilled);
            } else {
                $due = FieldInput::requiredDate(trim($this->originalDueOn), new FieldError('original_due_on', 'fees.opening.due_on_invalid'));
                app(RecordOpeningArrears::class)->handle($studentId, null, $amount, CarbonImmutable::parse($due), $this->description, $this->notBilled);
            }

            return true;
        }, fields: ['student_id' => 'admissionNo', 'enrolment_id' => 'admissionNo', 'admission_no' => 'admissionNo']);

        if ($saved === true) {
            $this->reset('admissionNo', 'amount', 'originalDueOn', 'notBilled');
            $this->showSaved((string) __('fees.opening.saved'));
        }
    }

    public function checkFile(): void
    {
        $file = $this->file;
        $this->file = null;
        if ($file === null) {
            $this->resetErrorBag();
            $this->addError('file', __('fees.opening.import.file_required'));

            return;
        }

        $import = $this->handleFieldErrors(fn (): FeeOpeningImport => app(StartOpeningImport::class)->handle($file));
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
            $this->handleFieldErrors(fn () => app(ConfirmOpeningImport::class)->handle($import));
        }
    }

    public function downloadTemplate(): StreamedResponse
    {
        return OpeningSheetReader::template();
    }

    private function import(): ?FeeOpeningImport
    {
        return $this->importId === null ? null : FeeOpeningImport::query()->withoutRows()->find($this->importId);
    }

    public function render(): View
    {
        $lock = app(OpeningBalancesLock::class);
        $switchOver = $lock->switchOver();
        $import = $this->import();
        $errors = $import === null ? [] : $import->errors;
        ksort($errors);

        return view('fees::livewire.opening-balances', [
            'switchOver' => $switchOver,
            'locked' => $lock->isLocked($switchOver),
            'feesOn' => app(SchoolModules::class)->isOn('fees'),
            // Not read on every poll while a job works on the import: the entries cannot change until it is done.
            'entries' => $import?->status->inProgress() === true ? [] : OpeningEntries::entries(self::SHOWN),
            'import' => $import,
            'errorRows' => array_slice($errors, 0, self::SHOWN, true),
            'moreErrors' => max(0, count($errors) - self::SHOWN),
            // A credit's number leads to its page (where it is voided) for whoever may see payments (re-review R1).
            'canSeePayments' => $this->may(FeesPermission::STATUS_VIEW),
            'school' => app(CurrentSchool::class)->require(),
            'kinds' => ['arrears' => (string) __('fees.opening.kind.arrears'), 'credit' => (string) __('fees.opening.kind.credit')],
        ])->title(__('fees.opening.title'));
    }
}
