<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\ConfirmOpeningImport;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RecordOpeningDeposit;
use App\Modules\Fees\Actions\StartOpeningImport;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Import\OpeningSheetReader;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\OpeningBalances as OpeningEntries;
use App\Modules\Fees\Support\OpeningBalancesLock;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Forms\VoidsFromDialog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `/fees/opening` (design 7.1, 3.16; C15): each student's opening balance, typed one at a time (arrears with their
 * original due date, a credit, or a security deposit held, pilot plan B2.3; a leaver ticked "left before fees started,
 * not billed"), or imported from Excel (the template, the upload, the check by row, then Import behind a confirm, as
 * the student import), and the entries made: an opening deposit with Void (VoidDeposit, with a reason in the kit's
 * void dialog) for whoever VoidDeposit::allows() now, the Action checking again. Locked once the switch-over month is
 * closed: the page says so and offers neither form. fees.setup.manage, checked on every request (boot). The import
 * shown is the one this page uploaded ($importId, locked).
 *
 * The action names avoid Livewire's own `$wire` aliases (upload, commit).
 */
#[Layout('ui::layouts.school')]
class OpeningBalances extends Component
{
    use HandlesFieldErrors, RequiresPermission, VoidsFromDialog, WithFileUploads;

    /** The entries and the rows with errors listed on the page. */
    public const int SHOWN = 200;

    public string $admissionNo = '';

    /** arrears, credit or deposit. */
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
            } elseif ($this->kind === 'deposit') {
                app(RecordOpeningDeposit::class)->handle($studentId, $amount, null, $this->notBilled);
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

    protected function requireVoidPage(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
    }

    /** The list voids a row, never itself. */
    protected function mayAskVoid(): bool
    {
        return false;
    }

    /** Only a standing opening deposit, for one who may void it now (a deposit received is voided elsewhere). */
    protected function mayAskVoidOf(string $about): bool
    {
        $deposit = self::openingDeposit($about);

        return $deposit !== null && $deposit->voided_at === null && app(VoidDeposit::class)->allows($deposit);
    }

    protected function voidWith(string $reason): string
    {
        $deposit = self::openingDeposit((string) $this->asked('void')) ?? abort(404);
        app(VoidDeposit::class)->handle($deposit, $reason);

        return (string) __('fees.opening.deposit_voided_now', ['number' => $deposit->receipt_no]);
    }

    /**
     * The Action's refusals about the deposit show above the page.
     *
     * @return array<string, string>
     */
    protected function voidFields(): array
    {
        return ['deposit' => 'formError'];
    }

    /** The question of the open Void dialog: the deposit it is about, by number and amount. */
    private function voidConfirm(): string
    {
        $deposit = self::openingDeposit((string) $this->asked('void'));

        return $deposit === null ? '' : (string) __('fees.opening.void_deposit_confirm', ['number' => $deposit->receipt_no, 'amount' => $deposit->amount->format()]);
    }

    private static function openingDeposit(string $id): ?FeeDeposit
    {
        return Str::isUuid($id) ? FeeDeposit::query()->whereKey($id)->where('kind', DepositKind::Opening)->first() : null;
    }

    /**
     * The ids of the standing opening deposits among $entries the signed-in user may void now.
     *
     * @param  list<array{deposit_id: string|null, voided: bool}>  $entries
     * @return array<string, true>
     */
    private static function voidable(array $entries): array
    {
        $ids = array_values(array_filter(array_map(fn (array $entry): ?string => $entry['voided'] ? null : $entry['deposit_id'], $entries)));
        $void = app(VoidDeposit::class);
        $voidable = [];
        foreach ($ids === [] ? [] : FeeDeposit::query()->whereKey($ids)->get() as $deposit) {
            if ($void->allows($deposit)) {
                $voidable[$deposit->id] = true;
            }
        }

        return $voidable;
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

        // Not read on every poll while a job works on the import: the entries cannot change until it is done.
        $entries = $import?->status->inProgress() === true ? [] : OpeningEntries::entries(self::SHOWN);

        $kinds = ['arrears' => (string) __('fees.opening.kind.arrears'), 'credit' => (string) __('fees.opening.kind.credit'), 'deposit' => (string) __('fees.opening.kind.deposit')];

        return view('fees::livewire.opening-balances', [
            'switchOver' => $switchOver,
            'locked' => $lock->isLocked($switchOver),
            'feesOn' => app(SchoolModules::class)->isOn('fees'),
            'entries' => $entries,
            'voidable' => self::voidable($entries),
            'voidConfirm' => $this->voidConfirm(),
            'import' => $import,
            'errorRows' => array_slice($errors, 0, self::SHOWN, true),
            'moreErrors' => max(0, count($errors) - self::SHOWN),
            // A credit's number leads to its page (where it is voided) for whoever may see payments (re-review R1).
            'canSeePayments' => $this->may(FeesPermission::STATUS_VIEW),
            'school' => app(CurrentSchool::class)->require(),
            'kinds' => $kinds,
            // A deposit is offered only while the school has an account for deposits (RecordOpeningDeposit refuses
            // otherwise, fees.deposit.not_set_up); the entries list still names one entered before.
            'kindOptions' => app(ChartAccounts::class)->idForMapping(DepositReceived::HELD) === null ? array_diff_key($kinds, ['deposit' => true]) : $kinds,
        ])->title(__('fees.opening.title'));
    }
}
