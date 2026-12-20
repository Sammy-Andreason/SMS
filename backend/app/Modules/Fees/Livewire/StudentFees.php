<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\PrintStatement;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RequestDepositRelease;
use App\Modules\Fees\Actions\RequestRefund;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\ChargeStatus;
use App\Modules\Fees\Calculation\HeldAdvance;
use App\Modules\Fees\Calculation\MonthRange;
use App\Modules\Fees\ChargeState;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\DuplicateReference;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\Queries\StudentFeeSummary;
use App\Modules\Fees\RefundStatus;
use App\Modules\Fees\Support\DepositAccounts;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Fees\Support\FeeEnrolmentView;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\People\Models\Student;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\OffersPostOnToday;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `/fees/students/{student}`: one student's fees (design 7.1), linked from People's student page (manifest
 * `studentLinks`). For now the read side of each enrolment (Queries\StudentFeeSummary): its billing period, what was
 * agreed, the plan history and the student's own heads, or the defaults while it has no fee enrolment (none is made
 * to show it), and its charges with what is still owed on each (C5b); and the student's payments, each with what
 * went to charges and what is held in advance (C7a; a voided payment holds nothing, Outstanding::STANDING). With
 * fees.charge.adjust, Add charge (C9, AddAdHocCharge): a charge by hand on one of the student's enrolments, saying so
 * when the head is charged once (`fees.adhoc.once_head_note`). On each charge (C10a), with fees.charge.adjust,
 * Cancel (CancelCharge: all that is left, an amount of it, or its months from one; at once or for the principal) and, with
 * fees.writeoff.request, Write off (RequestWriteOff), each in the kit's confirm dialog with a reason
 * (Platform\Ui\Forms\AsksToConfirm); a charge with a request waiting says so and offers neither. On each payment
 * holding advance (C10b), with fees.refund.request, Request refund (RequestRefund, D25), in the same dialog; what
 * refunds not rejected or void hold is shown and is not advance. C12: the balance at the top (what is owed, what of it
 * is overdue, what is held in advance, and what of that refunds asked for hold), each charge's status word
 * (Calculation\ChargeStatus), the buttons by permission (Record payment, Add charge, Propose concession, Request
 * refund, Request write-off), and the statement as a PDF (PrintStatement, audited) for whoever sees the page; and,
 * when the student holds advance free to use and owes a charge issued by today (freed by a refund rejected or voided,
 * or an allocation released: carry 3, no auto-apply), "advance could be applied" with Apply (ApplyAdvance,
 * fees.charge.adjust, as Needs attention offers it). fees.status.view.
 *
 * The security deposit (pilot plan B2.6), while the school has a `fees.deposit` account or the student a deposit: what
 * the books hold of it beside the balance; with fees.deposit.record, Record deposit (RecordDeposit; the amount
 * pre-filled with `fees.deposit.amount`; "the same transfer" offered once the Action refused the number for being on a
 * fee receipt or another student's deposit, and dropped when the number changes, R101; "post on today's date" once it
 * refused a closed month) and Release deposit (RequestDepositRelease: three parts and a reason, beside what is held and
 * what is owed now); and the history of the student's deposits (each with its number, status, the receipt to print,
 * and Void, VoidDeposit, where VoidDeposit::allows() says so: the principal voids an opening one after its day) and
 * releases (each with its status and RF- number).
 */
#[Layout('ui::layouts.school')]
class StudentFees extends Component
{
    use AsksToConfirm, HandlesFieldErrors, OffersPostOnToday, RequiresPermission;

    #[Locked]
    public string $recordId = '';

    /** The Add charge form is open. */
    public bool $adding = false;

    /**
     * The charge's id, made as the form opens (design 5.3): a save sent again (a lost response, a double click) is
     * the same charge (AddAdHocCharge, FormId). A new form, a new id.
     */
    #[Locked]
    public string $chargeFormId = '';

    /** The Add charge form: the enrolment and head chosen (ids the browser picks among the options), and the rest as typed. */
    public string $chargeEnrolment = '';

    public string $chargeHead = '';

    public string $chargeAmount = '';

    public string $chargeDueOn = '';

    public string $chargeDescription = '';

    /** The months it covers, `Y-m` each, or both empty. */
    public string $chargeFrom = '';

    public string $chargeTo = '';

    /**
     * The id of the cancellation, write-off or refund asked for in the open dialog, made as it opens (design 5.3): a
     * save sent again is the same request, adjustment or refund (CancelCharge, RequestWriteOff, RequestRefund, FormId).
     */
    #[Locked]
    public string $adjustFormId = '';

    /** The cancel dialog: '' for all that is left, or the first month cancelled (`Y-m-d`, one of the charge's own). */
    public string $cancelFrom = '';

    /** The cancel dialog's amount, as typed: blank for all that is left or the months chosen (C11, carry 3). */
    public string $cancelAmount = '';

    /** The write-off dialog's amount, as typed (what is owed, to start with). */
    public string $writeOffAmount = '';

    /** The refund dialog's amount, as typed (what the payment holds in advance, to start with; C10b). */
    public string $refundAmount = '';

    /** The Record deposit form is open (pilot plan B2.6). */
    public bool $depositing = false;

    /** The deposit's id, made as the form opens (design 5.3): a save sent again is the same deposit (RecordDeposit, FormId). */
    #[Locked]
    public string $depositFormId = '';

    /** The Record deposit form, as typed: the amount, the bank's date, the method (a PaymentMethod value), the account, the number, who paid, a note. */
    public string $depositAmount = '';

    public string $depositOn = '';

    public string $depositMethod = '';

    public string $depositAccount = '';

    public string $depositRef = '';

    public string $depositPayer = '';

    public string $depositNote = '';

    /** "The same transfer" (R22), ticked. */
    public bool $depositSameTransfer = false;

    /** Set once the Action refused the number for being on a fee receipt or another student's deposit: the tick is offered. */
    #[Locked]
    public bool $offerSameTransfer = false;

    /** The Release deposit form is open (pilot plan B2.6). */
    public bool $releasing = false;

    /** The release's id, made as the form opens: a save sent again is the same release (RequestDepositRelease, FormId). */
    #[Locked]
    public string $releaseFormId = '';

    /** The Release deposit form, as typed: the three parts (blank is nothing) and the reason. */
    public string $releaseRefund = '';

    public string $releaseDamages = '';

    public string $releaseFees = '';

    public string $releaseReason = '';

    public function mount(Student $student): void
    {
        $this->requirePermission(FeesPermission::STATUS_VIEW);
        $this->recordId = $student->id;
    }

    public function addCharge(): void
    {
        $this->requirePermission(FeesPermission::CHARGE_ADJUST);
        $this->resetErrorBag();
        $this->adding = true;
        $this->chargeFormId = (string) Str::uuid7();
        // The newest enrolment, once render() has the options.
        $this->chargeEnrolment = '';
        $this->chargeHead = '';
        $this->chargeAmount = '';
        $this->chargeDueOn = app(SchoolClock::class)->today()->toDateString();
        $this->chargeDescription = '';
        $this->chargeFrom = '';
        $this->chargeTo = '';
    }

    public function cancelCharge(): void
    {
        $this->adding = false;
        $this->resetErrorBag();
    }

    public function saveCharge(): void
    {
        $this->requirePermission(FeesPermission::CHARGE_ADJUST);

        $charge = $this->handleFieldErrors(function (): FeeCharge {
            $amount = $this->money('chargeAmount');
            if (! FieldInput::isDate($this->chargeDueOn)) {
                throw new FieldError('due_on', 'fees.adhoc.due_invalid');
            }

            return app(AddAdHocCharge::class)->handle($this->recordId, $this->chargeEnrolment, $this->chargeHead, $amount, CarbonImmutable::parse($this->chargeDueOn), $this->chargeDescription,
                self::month($this->chargeFrom, 'covers_from'), self::month($this->chargeTo, 'covers_to'), $this->chargeFormId);
        }, fields: [
            'enrolment_id' => 'chargeEnrolment', 'fee_head_id' => 'chargeHead', 'amount' => 'chargeAmount', 'due_on' => 'chargeDueOn',
            'description' => 'chargeDescription', 'covers_from' => 'chargeFrom', 'covers_to' => 'chargeTo', 'student_id' => 'formError',
        ]);

        if ($charge !== null) {
            $this->adding = false;
            // What the student's concessions took off it, said with the charge (full test walk 2, Major 2).
            $conceded = Money::sum(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::Concession)->get()
                ->map(fn (FeeChargeAdjustment $row): Money => $row->amount));
            session()->flash('status', $conceded->isPositive()
                ? __('fees.adhoc.added_conceded', ['description' => $charge->description, 'amount' => $charge->amount->format(), 'concession' => $conceded->format()])
                : __('fees.adhoc.added', ['description' => $charge->description, 'amount' => $charge->amount->format()]));
        }
    }

    /** Opens the cancel dialog for one of the student's charges (fees.charge.adjust). */
    public function askCancel(string $chargeId): void
    {
        $this->requirePermission(FeesPermission::CHARGE_ADJUST);
        $this->ask('cancel', $this->ownCharge($chargeId)->id);
    }

    /**
     * Cancels the charge the dialog is open for (CancelCharge): at once, or as a request for the principal, which the
     * page then shows waiting.
     */
    public function confirmCancel(): void
    {
        $this->requirePermission(FeesPermission::CHARGE_ADJUST);
        $chargeId = $this->asked('cancel');
        if ($chargeId === null) {
            return;
        }
        $charge = $this->ownCharge($chargeId);

        $done = $this->handleFieldErrors(function () use ($charge): FeeAdjustmentRequest|FeeChargeAdjustment {
            $from = $this->cancelFrom === '' ? null : (FieldInput::isDate($this->cancelFrom) ? CarbonImmutable::parse($this->cancelFrom) : throw new FieldError('from_month', 'fees.cancel.month_outside'));

            return app(CancelCharge::class)->handle($charge, $this->moneyOrNull('cancelAmount'), $from, $this->reason, $this->adjustFormId);
        }, fields: ['from_month' => 'cancelFrom', 'charge' => 'formError', 'form' => 'formError', 'amount' => 'cancelAmount']);

        if ($done !== null) {
            $this->stopAsking();
            session()->flash('status', $done instanceof FeeAdjustmentRequest
                ? __('fees.cancel.requested', ['charge' => $charge->description])
                : __('fees.cancel.done', ['charge' => $charge->description, 'amount' => $done->amount->format()]));
        }
    }

    /** Opens the write-off dialog for one of the student's charges (fees.writeoff.request), with what is owed on it. */
    public function askWriteOff(string $chargeId): void
    {
        $this->requirePermission(FeesPermission::WRITEOFF_REQUEST);
        $this->ask('write_off', $this->ownCharge($chargeId)->id);
    }

    /**
     * Each dialog's own fields as it opens (AsksToConfirm): a new form id, the whole charge to cancel, and what is
     * owed on the charge as the amount to write off.
     */
    protected function seedAsking(string $question): void
    {
        $this->adjustFormId = (string) Str::uuid7();
        $this->cancelFrom = '';
        $this->cancelAmount = '';
        $this->writeOffAmount = $question === 'write_off' ? Outstanding::ofCharge($this->ownCharge($this->askingAbout))->formatPlain() : '';
        $this->refundAmount = $question === 'refund' ? Outstanding::heldOnLine($this->ownLine($this->askingAbout))->formatPlain() : '';
    }

    /** Opens the refund dialog for one of the student's payment lines (fees.refund.request), with what it holds in advance. */
    public function askRefund(string $lineId): void
    {
        $this->requirePermission(FeesPermission::REFUND_REQUEST);
        $this->ask('refund', $this->ownLine($lineId)->id);
    }

    /** Asks the principal to approve a refund of the amount typed from the line the dialog is open for (RequestRefund, D25). */
    public function confirmRefund(): void
    {
        $this->requirePermission(FeesPermission::REFUND_REQUEST);
        $lineId = $this->asked('refund');
        if ($lineId === null) {
            return;
        }
        $line = $this->ownLine($lineId);

        $done = $this->handleFieldErrors(fn (): FeeRefund => app(RequestRefund::class)->handle($line, $this->money('refundAmount'), $this->reason, $this->adjustFormId),
            fields: ['amount' => 'refundAmount', 'line' => 'formError', 'form' => 'formError']);

        if ($done !== null) {
            $this->stopAsking();
            session()->flash('status', __('fees.refund.requested', ['amount' => $done->amount->format()]));
        }
    }

    /** One of this page's student's payment lines (an id from the browser, so checked). */
    private function ownLine(string $lineId): FeePaymentLine
    {
        return FeePaymentLine::query()->where('student_id', $this->recordId)->whereKey(Str::isUuid($lineId) ? $lineId : [])->firstOrFail();
    }

    /** Asks the principal to write off the amount typed of the charge the dialog is open for (RequestWriteOff). */
    public function confirmWriteOff(): void
    {
        $this->requirePermission(FeesPermission::WRITEOFF_REQUEST);
        $chargeId = $this->asked('write_off');
        if ($chargeId === null) {
            return;
        }
        $charge = $this->ownCharge($chargeId);

        $done = $this->handleFieldErrors(fn (): FeeAdjustmentRequest => app(RequestWriteOff::class)->handle($charge, $this->money('writeOffAmount'), $this->reason, $this->adjustFormId),
            fields: ['amount' => 'writeOffAmount', 'charge' => 'formError', 'form' => 'formError']);

        if ($done !== null) {
            $this->stopAsking();
            session()->flash('status', __('fees.writeoff.requested', ['charge' => $charge->description, 'amount' => $done->amount->format()]));
        }
    }

    /** One of this page's student's charges (an id from the browser, so checked). */
    private function ownCharge(string $chargeId): FeeCharge
    {
        return FeeCharge::query()->where('student_id', $this->recordId)->whereKey(Str::isUuid($chargeId) ? $chargeId : [])->firstOrFail();
    }

    /**
     * Opens the Record deposit form (fees.deposit.record): a new form id, the school's standard amount when it has one,
     * today, by mBoB.
     */
    public function openDeposit(): void
    {
        $this->requirePermission(FeesPermission::DEPOSIT_RECORD);
        $this->closeDepositForms();
        $this->depositing = true;
        $this->depositFormId = (string) Str::uuid7();
        $this->depositAmount = app(Settings::class)->moneyOrNull(DepositNumbers::AMOUNT_SETTING)?->formatPlain() ?? '';
        $this->depositOn = app(SchoolClock::class)->today()->toDateString();
        $this->depositMethod = PaymentMethod::Mbob->value;
        // The method's first account, once render() has the options.
        $this->depositAccount = '';
        $this->depositRef = '';
        $this->depositPayer = '';
        $this->depositNote = '';
        $this->depositSameTransfer = false;
        $this->offerSameTransfer = false;
        $this->clearPostOnToday();
    }

    /** Closes the deposit and release forms. */
    public function closeDepositForms(): void
    {
        $this->depositing = false;
        $this->releasing = false;
        $this->resetErrorBag();
    }

    /** A number changed is unchecked again: neither the tick nor its offer carries to it (R101). */
    public function updatedDepositRef(): void
    {
        $this->offerSameTransfer = false;
        $this->depositSameTransfer = false;
    }

    /** Another date is another month: "post on today's date" is no longer asked or offered. */
    public function updatedDepositOn(): void
    {
        $this->clearPostOnToday();
    }

    /** Records the deposit the form holds (RecordDeposit, which checks everything again). */
    public function saveDeposit(): void
    {
        $this->requirePermission(FeesPermission::DEPOSIT_RECORD);

        $deposit = $this->handleFieldErrors(function (): FeeDeposit {
            $amount = $this->money('depositAmount');
            if (! FieldInput::isDate($this->depositOn)) {
                throw new FieldError('received_on', 'fees.student.deposit_form.date_invalid');
            }
            $method = PaymentMethod::tryFrom($this->depositMethod) ?? throw new FieldError('method', 'fees.deposit.method_invalid');

            return app(RecordDeposit::class)->handle(new RecordDepositInput($this->depositFormId, $this->recordId, $amount, CarbonImmutable::parse($this->depositOn), $method,
                $this->depositAccount, $this->depositRef, $this->depositSameTransfer, $this->postOnToday, $this->depositPayer, $this->depositNote));
        }, fields: [
            'amount' => 'depositAmount', 'received_on' => 'depositOn', 'method' => 'depositMethod', 'deposit_account_id' => 'depositAccount', 'bank_ref' => 'depositRef',
            'payer_name' => 'depositPayer', 'note' => 'depositNote', 'student_id' => 'formError', 'form' => 'formError',
        ]);

        if ($deposit === null) {
            $this->offerPostOnTodayAfter(RecordDeposit::PERIOD_CLOSED);
            $this->offerSameTransfer = $this->offerSameTransfer || in_array($this->refusedKey, ['fees.deposit.reference_on_receipt', 'fees.deposit.reference_on_deposit'], true);

            return;
        }
        $this->depositing = false;
        session()->flash('status', __('fees.student.deposit_form.recorded', ['receipt' => $deposit->receipt_no, 'amount' => $deposit->amount->format()]));
    }

    /** Opens the Release deposit form (fees.deposit.record): a new form id, every part blank. */
    public function openRelease(): void
    {
        $this->requirePermission(FeesPermission::DEPOSIT_RECORD);
        $this->closeDepositForms();
        $this->releasing = true;
        $this->releaseFormId = (string) Str::uuid7();
        $this->releaseRefund = '';
        $this->releaseDamages = '';
        $this->releaseFees = '';
        $this->releaseReason = '';
    }

    /** Asks the principal to release the parts typed (RequestDepositRelease; blank is nothing). */
    public function saveRelease(): void
    {
        $this->requirePermission(FeesPermission::DEPOSIT_RECORD);

        $release = $this->handleFieldErrors(fn (): FeeDepositRelease => app(RequestDepositRelease::class)->handle($this->recordId,
            $this->moneyOrNull('releaseRefund') ?? Money::zero(), $this->moneyOrNull('releaseDamages') ?? Money::zero(), $this->moneyOrNull('releaseFees') ?? Money::zero(),
            $this->releaseReason, $this->releaseFormId),
            fields: ['refund_amount' => 'releaseRefund', 'damages_amount' => 'releaseDamages', 'fees_amount' => 'releaseFees', 'reason' => 'releaseReason', 'form' => 'formError', 'student_id' => 'formError']);

        if ($release !== null) {
            $this->releasing = false;
            session()->flash('status', __('fees.student.release.requested'));
        }
    }

    /** Opens the void dialog for one of the student's deposits, for whoever VoidDeposit lets void it now. */
    public function askVoidDeposit(string $depositId): void
    {
        $this->ask('void_deposit', $this->voidableDeposit($depositId)->id);
    }

    /** Voids the deposit the dialog is open for, with the reason typed (VoidDeposit, which checks who again). */
    public function confirmVoidDeposit(): void
    {
        $depositId = $this->asked('void_deposit');
        if ($depositId === null) {
            return;
        }
        $deposit = $this->voidableDeposit($depositId);

        if ($this->attempt(fn () => app(VoidDeposit::class)->handle($deposit, $this->reason), fields: ['reason' => 'reason', 'deposit' => 'formError'])) {
            $this->stopAsking();
            session()->flash('status', __('fees.student.deposits.voided_now', ['receipt' => $deposit->receipt_no]));
        }
    }

    /** One of this page's student's deposits that VoidDeposit lets the signed-in user void now; 403 otherwise. */
    private function voidableDeposit(string $depositId): FeeDeposit
    {
        $deposit = $this->ownDeposit($depositId);
        abort_unless(app(VoidDeposit::class)->allows($deposit), 403);

        return $deposit;
    }

    /** One of this page's student's deposits (an id from the browser, so checked). */
    private function ownDeposit(string $depositId): FeeDeposit
    {
        return FeeDeposit::query()->where('student_id', $this->recordId)->whereKey(Str::isUuid($depositId) ? $depositId : [])->firstOrFail();
    }

    /** The statement's period, `Y-m-d` each, as typed: blank from the first row, blank to today (review M9). */
    public string $statementFrom = '';

    public string $statementTo = '';

    /** The student's statement for the period chosen, as a PDF download (PrintStatement audits it). */
    public function statement(): ?StreamedResponse
    {
        $this->requirePermission(FeesPermission::STATUS_VIEW);
        $this->resetErrorBag(['statementFrom', 'statementTo']);
        $day = fn (string $typed, string $field): ?CarbonImmutable => trim($typed) === '' ? null : (FieldInput::isDate(trim($typed)) ? CarbonImmutable::parse(trim($typed)) : throw new FieldError($field, 'fees.statement.day_invalid'));
        $period = $this->handleFieldErrors(function () use ($day): array {
            [$from, $to] = [$day($this->statementFrom, 'statementFrom'), $day($this->statementTo, 'statementTo')];
            if ($from !== null && $to !== null && $to->lessThan($from)) {
                throw new FieldError('statementTo', 'fees.statement.period_order');
            }

            return [$from, $to];
        }, fields: ['statementFrom' => 'statementFrom', 'statementTo' => 'statementTo']);
        if ($period === null) {
            return null;
        }
        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        $bytes = app(PrintStatement::class)->handle($student, $period[0], $period[1]);

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, Str::slug($student->fullName()).'-statement.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** Applies the student's free advance to what they owe (ApplyAdvance, as Needs attention does; carry 3). */
    public function applyAdvance(): void
    {
        $this->requirePermission(FeesPermission::CHARGE_ADJUST);
        $made = $this->handleFieldErrors(fn (): int => app(ApplyAdvance::class)->handle($this->recordId, app(SchoolClock::class)->today()), fields: ['entry_date' => 'formError']);
        if ($made !== null) {
            session()->flash('status', trans_choice('fees.attention.advance_applied', $made, ['count' => $made]));
        }
    }

    public function render(): View
    {
        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        $school = app(CurrentSchool::class)->require();

        $canAdjust = $this->may(FeesPermission::CHARGE_ADJUST);
        $canWriteOff = $this->may(FeesPermission::WRITEOFF_REQUEST);
        $charges = self::charges($student, $canAdjust || $canWriteOff);
        $enrolments = [];
        foreach (StudentFeeSummary::forStudent($student) as $row) {
            $enrolment = $row['enrolment'];
            $enrolments[] = [
                'id' => $enrolment->id,
                'year' => $enrolment->academicYear->name,
                'class' => $enrolment->schoolClass->name ?? '',
                'status' => (string) __('people.students.enrolment_status.'.$enrolment->status->value),
                'charges' => $charges[$enrolment->id]['rows'] ?? [],
                'owed' => ($charges[$enrolment->id]['owed'] ?? Money::zero())->format(),
            ] + self::fees($row['fees']);
        }

        $payments = self::payments($student);
        $today = app(SchoolClock::class)->today();
        $owed = Money::sum(array_map(fn (array $row): Money => $row['owed'], $charges));
        $overdue = Money::sum(array_map(fn (array $row): Money => $row['overdue'], $charges));
        // Only for whoever may apply it (simplify #14): the advance free to use today, and whether a charge is owed.
        $held = $this->may(FeesPermission::CHARGE_ADJUST) ? Money::sum(array_map(fn (HeldAdvance $line): Money => $line->held, Outstanding::heldAdvance($student->id, $today))) : Money::zero();
        $canApplyAdvance = $held->isPositive() && (Outstanding::openCharges([$student->id], $today, withOffers: false)[$student->id] ?? []) !== [];
        // The books' figure is the headline (review I3, carry 1): what the student may use plus what refunds asked for
        // or approved still hold; what is free to use beside it when they differ.
        $books = $payments['advance']->plus($payments['asked']);
        // The enrolments a charge may go on are the page's own (not void, newest year first); the newest by default.
        $enrolmentOptions = [];
        foreach ($enrolments as $row) {
            $enrolmentOptions[$row['id']] = $row['year'].' · '.$row['class'];
        }
        if ($this->adding && ! isset($enrolmentOptions[$this->chargeEnrolment])) {
            $this->chargeEnrolment = (string) array_key_first($enrolmentOptions);
        }
        $deposit = $this->deposit($student->id, $today);
        $heads = $this->adding ? FeeHead::query()->chargeable()->orderBy('position')->get(['id', 'name', 'basis'])->keyBy('id') : null;

        return view('fees::livewire.student-fees', [
            'name' => $student->fullName(),
            'student' => $student,
            'enrolments' => $enrolments,
            'payments' => $payments['rows'],
            'advance' => $payments['advance']->format(),
            'balance' => ['owed' => $owed->format(), 'overdue' => $overdue->format(), 'advance' => $books->format(), 'free' => $payments['asked']->isPositive() ? $payments['advance']->format() : null],
            'canApplyAdvance' => $canApplyAdvance,
            'freeAdvance' => $held->format(),
            'recordUrl' => $this->addUrlFor(FeesPermission::PAYMENT_RECORD, 'fees.payments.record', ['student' => $student->id]),
            'proposeUrl' => $enrolments === [] ? null : $this->addUrlFor(FeesPermission::CONCESSION_MANAGE, 'fees.concessions.create', ['enrolment' => $enrolments[0]['id']]),
            'canAdjust' => $canAdjust,
            'canWriteOff' => $canWriteOff,
            'canRefund' => $this->may(FeesPermission::REFUND_REQUEST),
            'asked' => self::askedCharge($charges, $this->askingAbout),
            'askedLine' => collect($payments['rows'])->firstWhere('line', $this->askingAbout),
            'enrolmentOptions' => $enrolmentOptions,
            'headOptions' => $heads?->map(fn (FeeHead $head): string => $head->name)->all() ?? [],
            'onceHead' => $heads?->get($this->chargeHead)?->basis->isOnce() ?? false,
            'deposit' => $deposit,
            'hints' => array_map(PlanDiscountOffers::hint(...), PlanDiscountOffers::forStudent($student->id, $today)),
            'studentUrl' => $this->may('people.student.view') ? route('people.students.show', ['school' => $school, 'student' => $student]) : null,
        ])->title($student->fullName());
    }

    /**
     * The security deposit's part of the page (pilot plan B2.6): whether it is shown at all (the school has a
     * `fees.deposit` account, or the student a deposit), what the books hold, the buttons by permission, the open
     * form's options, and the history: each deposit (its number, kind, day, method and number, amount, status, the
     * receipt to print for one received, and Void where VoidDeposit allows it now) and each release.
     *
     * @return array{shown: bool, held: string, canRecord: bool, canRelease: bool, available: string, owedNow: string, owedNowHint: string|null, stillToBill: string|null, methodOptions: array<string, string>, accountOptions: array<string, string>, isCheque: bool, needsReference: bool, claimWaiting: bool, deposits: list<array<string, mixed>>, releases: list<array<string, mixed>>, asked: array{receipt: string, amount: string}|null}
     */
    private function deposit(string $studentId, CarbonImmutable $today): array
    {
        $setUp = app(DepositAccounts::class)->isSetUp();
        $deposits = FeeDeposit::query()->where('student_id', $studentId)->orderByDesc('received_on')->orderByDesc('id')->get();
        $releases = FeeDepositRelease::query()->where('student_id', $studentId)->orderByDesc('requested_on')->orderByDesc('id')->get();
        $available = DepositsHeld::available($studentId);
        $canRecord = $setUp && $this->may(FeesPermission::DEPOSIT_RECORD);
        $school = app(CurrentSchool::class)->require();
        $void = app(VoidDeposit::class);

        $method = PaymentMethod::tryFrom($this->depositMethod);
        $accounts = $this->depositing ? app(DepositAccounts::class)->forMethod($method) : [];
        if ($this->depositing && ! isset($accounts[$this->depositAccount])) {
            $this->depositAccount = (string) array_key_first($accounts);
        }
        $asked = $this->asking === 'void_deposit' ? $deposits->firstWhere('id', $this->askingAbout) : null;
        $statuses = self::depositStatuses($deposits, $releases);

        return [
            'shown' => $setUp || $deposits->isNotEmpty(),
            'held' => (DepositsHeld::perStudent([$studentId])[$studentId] ?? Money::zero())->format(),
            'canRecord' => $canRecord,
            'canRelease' => $canRecord && $available->isPositive(),
            'available' => $available->format(),
            'owedNow' => $this->releasing ? (Outstanding::owedNow([$studentId], $today)[$studentId] ?? Money::zero())->format() : '',
            'owedNowHint' => $this->releasing ? PlanDiscountOffers::owedNowHint(PlanDiscountOffers::byStudent([$studentId], $today), $studentId) : null,
            'stillToBill' => $this->releasing ? LeaverCharges::stillToBillText(LeaverCharges::stillToBill([$studentId], $today), $studentId) : null,
            'methodOptions' => PaymentMethod::options(receivedOnly: true),
            'accountOptions' => $accounts,
            'isCheque' => $method === PaymentMethod::Cheque,
            'needsReference' => $method?->needsReference() ?? false,
            // Payment proof from a parent waiting with the number typed (pilot browser test, Minor 17; the payment form's R174).
            'claimWaiting' => $this->depositing && $method !== null && DuplicateReference::claimWaiting($method, $this->depositRef),
            'deposits' => array_values($deposits->map(fn (FeeDeposit $row): array => [
                'status' => $statuses[$row->id]['status'] ?? (string) __('fees.student.deposits.status.voided'),
                'id' => $row->id,
                'number' => $row->receipt_no,
                'kind' => (string) __('fees.student.deposits.kind.'.$row->kind->value),
                'date' => $row->received_on->translatedFormat(Column::DATE_FORMAT),
                'method' => (string) __('fees.payment.method.'.$row->method->value).($row->bank_ref === null ? '' : ' · '.$row->bank_ref),
                'amount' => $row->amount->format(),
                'voided' => $row->voided_at !== null,
                'printUrl' => $row->kind === DepositKind::Received ? route('fees.deposits.print', ['school' => $school, 'deposit' => $row]) : null,
                // Only while none of this deposit is asked back or released, as its status says (browser fix review m2);
                // VoidDeposit refuses on the pool (available below its amount), which a held deposit always passes: the
                // releases holding were all laid on older deposits.
                'canVoid' => $row->voided_at === null && ($statuses[$row->id]['held'] ?? false) && $void->allows($row),
            ])->all()),
            'releases' => array_values($releases->map(fn (FeeDepositRelease $row): array => [
                'asked' => $row->requested_on->translatedFormat(Column::DATE_FORMAT),
                'refund' => $row->refund_amount->format(),
                'damages' => $row->damages_amount->format(),
                'fees' => $row->fees_amount->format(),
                'status' => (string) __('fees.student.deposits.release_status.'.$row->status->value),
                // The principal's reason beside a rejected one (browser test, Minor 12): the reject dialog says the accountant sees it.
                'rejectedBecause' => $row->status === DepositReleaseStatus::Rejected ? $row->decision_reason : null,
                'number' => $row->refund_no ?? '',
                'reason' => $row->reason,
            ])->all()),
            'asked' => $asked instanceof FeeDeposit ? ['receipt' => $asked->receipt_no, 'amount' => $asked->amount->format()] : null,
        ];
    }

    /**
     * Each standing deposit's status in words, and whether none of it is taken (pilot browser test, Major 3; browser fix
     * review I1, m2). The releases that hold part of the deposits (requested, approved or paid: what
     * DepositsHeld::available() takes off) are laid against the deposits oldest first, each taking from the oldest
     * deposit not yet used up. A deposit none of which is taken is held; one partly taken is part released; one taken
     * whole is worded by the release that took its last part: asked back while it waits, approved with a refund still
     * to pay, released on the day it was approved when it has no refund (it posts then and is never marked paid), or
     * released with the voucher and day once paid. A rejected or voided release takes nothing.
     *
     * @param  Collection<int, FeeDeposit>  $deposits
     * @param  Collection<int, FeeDepositRelease>  $releases
     * @return array<string, array{status: string, held: bool}> by deposit id; voided ones left out
     */
    private static function depositStatuses(Collection $deposits, Collection $releases): array
    {
        $standing = $deposits->filter(fn (FeeDeposit $row): bool => $row->voided_at === null)->sortBy([['received_on', 'asc'], ['id', 'asc']])->values();
        $holding = $releases->filter(fn (FeeDepositRelease $row): bool => in_array($row->status, DepositReleaseStatus::holding(), true))
            ->sortBy([['requested_on', 'asc'], ['id', 'asc']])->values();
        $parts = array_map(fn (FeeDepositRelease $row): array => [$row, $row->total()], $holding->all());

        $statuses = [];
        foreach ($standing as $deposit) {
            $left = $deposit->amount;
            $last = null;
            while ($left->isPositive() && $parts !== []) {
                [$release, $part] = $parts[0];
                $taken = $part->min($left);
                $left = $left->minus($taken);
                $last = $release;
                $part = $part->minus($taken);
                if ($part->isPositive()) {
                    $parts[0] = [$release, $part];
                } else {
                    array_shift($parts);
                }
            }
            $statuses[$deposit->id] = match (true) {
                $last === null => ['status' => (string) __('fees.student.deposits.status.standing'), 'held' => true],
                $left->isPositive() => ['status' => (string) __('fees.student.deposits.status.part_released'), 'held' => false],
                default => ['status' => self::releasedBy($last), 'held' => false],
            };
        }

        return $statuses;
    }

    /** A deposit taken whole, in words, by the release that took its last part (depositStatuses()). */
    private static function releasedBy(FeeDepositRelease $release): string
    {
        $day = fn (?CarbonImmutable $on): string => $on?->translatedFormat(Column::DATE_FORMAT) ?? '';

        return match (true) {
            $release->status === DepositReleaseStatus::Requested => (string) __('fees.student.deposits.status.asked_back'),
            $release->status === DepositReleaseStatus::Approved && $release->refund_amount->isPositive() => (string) __('fees.student.deposits.status.approved_to_pay'),
            $release->status === DepositReleaseStatus::Approved => (string) __('fees.student.deposits.status.released_on', ['date' => $day($release->entry_date)]),
            $release->refund_no === null => (string) __('fees.student.deposits.status.released_on', ['date' => $day($release->paid_on ?? $release->entry_date)]),
            default => (string) __('fees.student.deposits.status.released', ['voucher' => $release->refund_no, 'date' => $day($release->paid_on)]),
        };
    }

    /**
     * The student's charges by enrolment, in the order issued, each with what is still owed on it (Queries\Outstanding),
     * and each enrolment's total still owed.
     *
     * With $actions (the user may cancel or write off), each row also says what waits for the principal on it (a
     * cancellation or write-off asked for: then neither can be asked again), whether anything is left of it to cancel
     * (not cancelled or written off already), and the months it may be cancelled from (`Y-m-d` => "July 2026": a plan
     * charge of several months not part cancelled already, review C1; its first month is the whole, so left out).
     *
     * Each row also has its live plan discount offer worded (PlanDiscountOffers::text(), ruling C-10), or null.
     *
     * Each row also has its status word (Calculation\ChargeStatus, with the school's grace days, D4), and each enrolment
     * what of its total is overdue.
     *
     * @return array<string, array{rows: list<array{id: string, description: string, issued: string, due: string, amount: string, takenOff: string|null, owed: string, offer: string|null, status: string, tone: string, owing: bool, cancellable: bool, months: array<string, string>, waiting: string|null}>, owed: Money, overdue: Money}>
     */
    private static function charges(Student $student, bool $actions): array
    {
        $charges = FeeCharge::query()->where('student_id', $student->id)->orderBy('issued_on')->orderBy('id')->get();
        $owed = Outstanding::of($charges);
        $facts = ChargeFactsReader::factsOf($charges);
        $today = app(SchoolClock::class)->today();
        $grace = app(Settings::class)->int('fees.grace_days');
        $taken = $actions ? Outstanding::takenOff($charges) : [];
        $offers = PlanDiscountOffers::live([$student->id], $today);
        $takenOff = self::takenOffWords($charges->modelKeys());
        $waiting = $actions ? FeeAdjustmentRequest::query()->whereIn('fee_charge_id', $charges->modelKeys())->where('status', AdjustmentRequestStatus::Submitted)->pluck('kind', 'fee_charge_id') : collect();
        $byEnrolment = [];
        foreach ($charges as $charge) {
            $outstanding = $owed[$charge->id] ?? Money::zero();
            $kind = $waiting[$charge->id] ?? null;
            $cancelled = $taken[$charge->id]['cancelled'] ?? Money::zero();
            $status = ChargeStatus::of($facts[$charge->id], $today, $grace);
            $byEnrolment[$charge->enrolment_id]['rows'][] = [
                'id' => $charge->id,
                'status' => $status->label(),
                'tone' => $status->tone(),
                'owing' => $status->owing(),
                'cancellable' => $charge->amount->compare($cancelled->plus($taken[$charge->id]['writtenOff'] ?? Money::zero())) > 0,
                'months' => $actions && $cancelled->isZero() ? self::cancellableMonths($charge) : [],
                'waiting' => $kind instanceof AdjustmentKind ? (string) __('fees.student.waiting.'.$kind->value) : null,
                'description' => $charge->description,
                'issued' => $charge->issued_on->translatedFormat(Column::DATE_FORMAT),
                'due' => $charge->due_on->translatedFormat(Column::DATE_FORMAT),
                'amount' => $charge->amount->format(),
                'takenOff' => $takenOff[$charge->id] ?? null,
                'owed' => $outstanding->format(),
                'offer' => PlanDiscountOffers::textFor($offers, $charge->id),
            ];
            $byEnrolment[$charge->enrolment_id]['owed'] = ($byEnrolment[$charge->enrolment_id]['owed'] ?? Money::zero())->plus($outstanding);
            $byEnrolment[$charge->enrolment_id]['overdue'] = ($byEnrolment[$charge->enrolment_id]['overdue'] ?? Money::zero())->plus($status === ChargeState::Overdue ? $outstanding : Money::zero());
        }

        return $byEnrolment;
    }

    /**
     * What is taken off each charge by the adjustments in force, by kind in AdjustmentKind's order, worded
     * ("Concession: Nu. 7,500.00 · Discount for paying in time: Nu. 7,500.00"; pilot browser test, minor 13), so the
     * tab says why a charge owes less than its amount. Charges with none are left out.
     *
     * @param  array<int, mixed>  $chargeIds
     * @return array<string, string>
     */
    private static function takenOffWords(array $chargeIds): array
    {
        if ($chargeIds === []) {
            return [];
        }
        $sums = [];
        foreach (Outstanding::inForce()->whereIn('fee_charge_adjustments.fee_charge_id', $chargeIds)
            ->selectRaw('fee_charge_adjustments.fee_charge_id, fee_charge_adjustments.kind, sum(fee_charge_adjustments.amount)::bigint as total')
            ->groupBy('fee_charge_adjustments.fee_charge_id', 'fee_charge_adjustments.kind')->toBase()->get() as $row) {
            /** @var object{fee_charge_id: string, kind: string, total: int|string} $row */
            $sums[$row->fee_charge_id][$row->kind] = Money::chhetrum((int) $row->total);
        }
        $words = [];
        foreach ($sums as $chargeId => $kinds) {
            $parts = [];
            foreach (AdjustmentKind::cases() as $kind) {
                if (isset($kinds[$kind->value])) {
                    $parts[] = (string) __('fees.student.taken_off', ['kind' => __('fees.statement.kind.'.$kind->value), 'amount' => $kinds[$kind->value]->format()]);
                }
            }
            $words[$chargeId] = implode(' · ', $parts);
        }

        return $words;
    }

    /**
     * The months after its first a charge may be cancelled from, `Y-m-d` => "July 2026"; none for a charge with no
     * months or of one month.
     *
     * @return array<string, string>
     */
    private static function cancellableMonths(FeeCharge $charge): array
    {
        $months = [];
        if ($charge->covers_from !== null && $charge->covers_to !== null && ($charge->months ?? 0) > 1) {
            foreach (array_slice(MonthRange::monthsBetween($charge->covers_from, $charge->covers_to), 1) as $month) {
                $months[$month->toDateString()] = MonthLabels::month($month);
            }
        }

        return $months;
    }

    /**
     * The student's part of each payment, newest first: the receipt, the bank's date, the method and reference, what
     * the student's line was, what of it its allocations in force put on charges, what refunds not rejected or void
     * hold of it (C10b), and the rest, held in advance; and the advance of them all (Outstanding::advancePerStudent()'s
     * figure for the student).
     *
     * And what refunds asked for or approved, not yet paid, hold of the student's advance (`asked`: the books still hold it).
     *
     * @return array{rows: list<array{line: string, receipt: string, received: string, method: string, reference: string, paid: string, allocated: string, refunded: string, advance: string, holds: bool, voided: bool}>, advance: Money, asked: Money}
     */
    private static function payments(Student $student): array
    {
        // One read: the student's lines, newest first, with what Outstanding says of each, and their payment's columns.
        $rows = Outstanding::linesOf($student->id)
            ->addSelect('fee_payments.receipt_no', 'fee_payments.received_on', 'fee_payments.method', 'fee_payments.bank_ref')->toBase()->get();

        $lines = [];
        $advance = Money::zero();
        foreach ($rows as $row) {
            /** @var object{id: string, amount: int|string, receipt_no: string, received_on: string, method: string, bank_ref: string|null, allocated: int|string, refunded: int|string, held: int|string, standing: bool} $row */
            $held = Money::chhetrum((int) $row->held);
            $advance = $advance->plus($held);
            $lines[] = [
                'line' => $row->id,
                'receipt' => $row->receipt_no,
                'received' => CarbonImmutable::parse($row->received_on)->translatedFormat(Column::DATE_FORMAT),
                'method' => (string) __('fees.payment.method.'.$row->method),
                'reference' => $row->bank_ref ?? '',
                'paid' => Money::chhetrum((int) $row->amount)->format(),
                'allocated' => Money::chhetrum((int) $row->allocated)->format(),
                'refunded' => Money::chhetrum((int) $row->refunded)->format(),
                'advance' => $held->format(),
                'holds' => $held->isPositive(),
                'voided' => ! $row->standing,
            ];
        }

        $asked = Money::sum(FeeRefund::query()->where('student_id', $student->id)->whereIn('status', [RefundStatus::Submitted, RefundStatus::Approved])->get(['amount'])->map(fn (FeeRefund $refund): Money => $refund->amount));

        return ['rows' => $lines, 'advance' => $advance, 'asked' => $asked];
    }

    /**
     * The charge the open dialog is about, from the rows the page already read (charges()): its description, what is
     * owed, and the months it may be cancelled from.
     *
     * @param  array<string, array{rows: list<array{id: string, description: string, owed: string, months: array<string, string>, ...}>, owed: Money, overdue: Money}>  $charges
     * @return array{description: string, owed: string, months: array<string, string>}|null
     */
    private static function askedCharge(array $charges, string $chargeId): ?array
    {
        foreach ($charges as $enrolment) {
            foreach ($enrolment['rows'] as $row) {
                if ($row['id'] === $chargeId) {
                    return ['description' => $row['description'], 'owed' => $row['owed'], 'months' => $row['months']];
                }
            }
        }

        return null;
    }

    /** A month typed (`Y-m`) as its first day; empty as none; anything else refused on $field. */
    private static function month(string $typed, string $field): ?CarbonImmutable
    {
        $typed = trim($typed);
        if ($typed === '') {
            return null;
        }

        return preg_match('/^\d{4}-\d{2}$/', $typed) === 1 && FieldInput::isDate($typed.'-01') ? CarbonImmutable::parse($typed.'-01') : throw new FieldError($field, 'fees.adhoc.month_invalid');
    }

    /**
     * @return array{setUp: bool, onDefaults: bool, period: string, kind: string, plans: list<array{from: string, plan: string}>, heads: list<array{head: string, from: string, to: string}>}
     */
    private static function fees(FeeEnrolmentView $fees): array
    {
        return [
            'setUp' => $fees->feeEnrolmentId !== null,
            'onDefaults' => $fees->onDefaults,
            'period' => $fees->periodLabel(),
            'kind' => $fees->kindLabel(),
            'plans' => array_map(fn (array $row): array => ['from' => MonthLabels::month($row['from']), 'plan' => FeeEnrolmentView::planLabel($row['plan'])], $fees->plans),
            'heads' => array_map(fn (array $row): array => ['head' => $row['head'], 'from' => MonthLabels::month($row['from']), 'to' => $row['to'] === null ? '' : MonthLabels::month($row['to'])], $fees->heads),
        ];
    }
}
