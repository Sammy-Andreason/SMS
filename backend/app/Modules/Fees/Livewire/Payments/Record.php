<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Payments;

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\Allocator;
use App\Modules\Fees\Calculation\OpenCharge;
use App\Modules\Fees\DuplicateWarningKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\DuplicateReference;
use App\Modules\Fees\Queries\DuplicateWarning;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\Queries\StudentLookup;
use App\Modules\Fees\Support\DepositAccounts;
use App\Modules\Fees\Support\ReceiptLinks;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\BankLines;
use App\Platform\Ui\BankLineSave;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\OffersPostOnToday;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\NextPageDocument;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/payments/record` (design 7.4): the payment form, built for the 30-second target and the keyboard. The
 * search box is focused on open (a student's name, admission number, or a guardian's phone, in this school only);
 * arrow keys move through what it finds and Enter chooses. The student's open charges show, with the students who
 * share a guardian with them offered below, unticked (D17). Then, in tab order: the amount (prefilled with what the
 * students chosen owe), the method (the clerk's last), the journal number (hidden for cash, which has none; the
 * duplicate check runs as it is left), the bank's date (today) and the account it was paid into (only those
 * RecordPayment takes for the method; the browser remembers the last one per method, a convenience only). The
 * allocation is shown as the default order makes it (D15) and can be changed. Save and print (the form's submit,
 * so Enter sends it) records the payment (RecordPayment), stores its receipt (RenderReceipt), prints it, and returns
 * a clean form with the search focused and a new form id.
 *
 * One amount among several students: each in turn (the student chosen first, then the ticked ones in name order)
 * is given what they owe, and what is left is the first student's advance; the clerk can change each part, and the
 * amount follows the parts. A student's allocation, untouched, is left to RecordPayment's default order (no split
 * is sent, so the charges are settled as they stand under its locks); once the clerk changes it, the split typed is
 * sent, and the Allocator checks it. Ticking a sibling fills the amount from what the students owe only while the
 * clerk has typed none; a typed amount is shared out instead. The amount and the parts go to the server as their
 * field is left, so the allocation shown follows them; a save that arrives in the same request as a change to them
 * (Enter pressed inside the field), with several students or an allocation the clerk changed, records nothing and
 * shows the new figures to be checked and saved again, so what is saved is always what was on the screen.
 *
 * Opened from a bank line (Banking's Reconcile screen, plan M4, through the `bankLineLinks` registry: Fees imports no
 * Banking), the query may carry the line's `amount`, `date`, `reference` and `account` (the bank's ledger account id).
 * They are starting values only, each taken only if the form would take it (an account RecordPayment takes for a
 * method, on a method that takes it; a real day; an amount above nothing; a reference of at most 255 characters), and
 * the amount stays when the student is chosen. Nothing is recorded without the clerk's Save. The query's `line` (the
 * line's id) has the payment saved matched to that line, and the Reconcile screen opens saying so (Platform\Ui\BankLines,
 * live test M4); without one, or a line no longer to match, the next form is a clean one. A line it may still match
 * fixes the account to the line's own bank, whatever the link's `account` says: the only account offered, and the only
 * one RecordPayment takes (live re-test N6), shown as words with "From the statement line" (N8); the save is Save, not
 * Save and print, and the receipt is printed from the Reconcile screen (N7). A line matched or set aside already (the
 * browser's Back after a save from it) is said to be, with a link back to Reconcile, and the form is not offered;
 * RecordPayment refuses such a line under its lock too (N9). To use another account, the clerk opens the form on its own.
 */
#[Layout('ui::layouts.school')]
class Record extends Component
{
    use HandlesFieldErrors, OffersPostOnToday, RequiresPermission;

    /** The payment's id, made when the form opens and again after each save (design 5.3). */
    #[Locked]
    public string $formId = '';

    public string $search = '';

    /** Which of the search's students Enter chooses. */
    public int $highlight = 0;

    /** The student chosen first. */
    #[Locked]
    public ?string $studentId = null;

    /** @var list<string> the siblings ticked: choices the browser sends, kept to the siblings offered */
    public array $ticked = [];

    /** The whole amount, in ngultrum as typed. */
    public string $amount = '';

    public string $method = '';

    public string $bankRef = '';

    /** The bank's date, Y-m-d. */
    public string $receivedOn = '';

    public string $depositAccount = '';

    /** @var array<string, string> each student's part, by student id, as typed (shown with more than one student) */
    public array $shares = [];

    /** @var array<string, array<string, string>> the allocation, by student id and charge id, as typed */
    public array $split = [];

    /** @var array<string, bool> the students whose allocation the clerk changed */
    #[Locked]
    public array $splitEdited = [];

    /** @var list<string> the duplicate check's warnings for the journal number, which refuse nothing */
    #[Locked]
    public array $warnings = [];

    /**
     * Whether the number typed is on a standing security deposit (a warning of the kind Deposit), so the form offers
     * "the same transfer" (pilot plan B2.2a, R22). Set only by checkReference().
     */
    #[Locked]
    public bool $offerSameTransfer = false;

    /** The clerk's "the same transfer": the fees and the deposit paid in one transfer. Sent only while offered. */
    public bool $sameTransfer = false;

    /** Whether the clerk typed the amount or a part (then ticking a sibling shares it out rather than replacing it). */
    #[Locked]
    public bool $amountTyped = false;

    /** The payment last saved here, for its receipt link. */
    #[Locked]
    public ?string $savedPaymentId = null;

    /**
     * The figures a save was held back for (`fees.payments.record.check_amounts`, warn style), as figures(): set by a
     * save that came with a change to the amount or a part. The note shows while the figures are still those, so any
     * change to them (the amount, a part, the allocation, the students ticked) takes it away, and the next save or a
     * fresh form clears it.
     */
    #[Locked]
    public ?string $checkedFor = null;

    /** The bank line's amount, as the link carries it (plan M4): a starting value only. */
    #[Locked]
    #[Url(as: 'amount', except: '')]
    public string $lineAmount = '';

    /** The bank line's date, `Y-m-d`. */
    #[Locked]
    #[Url(as: 'date', except: '')]
    public string $lineDate = '';

    /** The bank line's reference. */
    #[Locked]
    #[Url(as: 'reference', except: '')]
    public string $lineReference = '';

    /** The bank's ledger account id. */
    #[Locked]
    #[Url(as: 'account', except: '')]
    public string $lineAccount = '';

    /** The bank line itself (its id): the payment saved is matched to it, and the Reconcile screen opens (live test M4). */
    #[Locked]
    #[Url(as: 'line', except: '')]
    public string $lineId = '';

    /**
     * Opened from a line it may still match: the ledger account id of the line's own bank (Platform\Ui\BankLines, never
     * the link's `account`), the only account offered and the only one RecordPayment takes (live re-test N6).
     */
    #[Locked]
    public ?string $lineBank = null;

    /**
     * Opened from a line matched or set aside already (the browser's Back after a save from it, or another tab): the
     * address of its Reconcile screen. The form then says so and offers no save (live re-test N9).
     */
    #[Locked]
    public ?string $lineDone = null;

    /** This request changed the amount or a part where that changes what a save records (not kept between requests). */
    private bool $figuresChanged = false;

    /** @var array{string, list<Student>}|null this request's siblings, with the student they are of */
    private ?array $siblingsMemo = null;

    /** @var array<string, array<string, string>> this request's deposit accounts, by method */
    private array $accountsMemo = [];

    /** @var array{string, list<Student>}|null this request's search results, with the search */
    private ?array $foundMemo = null;

    /** @var array{string, array<string, list<OpenCharge>>}|null this request's open charges, with the students they are of (nothing is written between a hook and the render) */
    private ?array $openMemo = null;

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::PAYMENT_RECORD);
        $this->fresh();
        $this->lineBank = app(BankLines::class)->bankOf($this->lineId);
        $this->lineDone = $this->lineBank === null ? app(BankLines::class)->done($this->lineId) : null;
        if ($this->lineDone === null) {
            $this->fromBankLine();
        }
        // Opened from a student's fees tab (`?student=`): that student chosen (pilot browser test, Minor 19). An id that
        // is no student of this school chooses nobody.
        $for = request()->query('student');
        if ($this->lineId === '' && is_string($for)) {
            $this->choose($for);
        }
    }

    public function updatedSearch(): void
    {
        $this->highlight = 0;
    }

    /** The arrow keys in the search box. */
    public function moveHighlight(int $by): void
    {
        $found = count($this->found());
        $this->highlight = $found === 0 ? 0 : max(0, min($found - 1, $this->highlight + $by));
    }

    /** Enter in the search box. */
    public function chooseHighlighted(): void
    {
        $found = $this->found();
        $student = $found[$this->highlight] ?? $found[0] ?? null;
        if ($student !== null) {
            $this->choose($student->id);
        }
    }

    public function choose(string $studentId): void
    {
        $student = Str::isUuid($studentId) ? Student::query()->find($studentId) : null;
        if ($student === null) {
            return;
        }

        $this->studentId = $student->id;
        $this->reset('ticked', 'search', 'highlight');
        $this->clearAllocation();
        $this->clearPostOnToday();
        $this->resetErrorBag();
        // A bank line's amount stays as the amount paid; otherwise it is what the students owe.
        $fromLine = self::parsed($this->lineAmount);
        if ($fromLine !== null && $fromLine->isPositive()) {
            $this->amount = $fromLine->formatPlain();
            $this->amountTyped = true;
        }
        $this->recompute(fromDues: ! $this->amountTyped);
        $this->dispatch('payment-student-chosen');
    }

    /** Back to the search, keeping the rest of the form. */
    public function changeStudent(): void
    {
        $this->reset('studentId', 'ticked');
        $this->clearAllocation();
        $this->dispatch('payment-form-reset');
    }

    public function updatedTicked(): void
    {
        $offered = array_map(fn (Student $sibling): string => $sibling->id, $this->siblings());
        $this->ticked = array_values(array_filter(array_unique(array_filter($this->ticked, is_string(...))), fn (string $id): bool => in_array($id, $offered, true)));
        // An amount the clerk typed is shared out among the students; none typed, it is what they owe.
        $this->recompute(fromDues: ! $this->amountTyped);
    }

    public function updatedAmount(): void
    {
        $this->amountTyped = true;
        $this->figuresChanged = count($this->studentIds()) > 1 || in_array(true, $this->splitEdited, true);
        $this->recompute(fromDues: false);
    }

    /** A part changed: the amount follows the parts, and that student's allocation goes back to the default order. */
    public function updatedShares(mixed $value, ?string $studentId = null): void
    {
        // The key is the browser's: only a student on the form is worked out.
        if ($studentId === null || ! in_array($studentId, $this->studentIds(), true)) {
            return;
        }
        $parts = [];
        foreach ($this->studentIds() as $id) {
            $part = self::parsed($this->shares[$id] ?? '');
            if ($part === null) {
                return;
            }
            $parts[] = $part;
        }
        $this->amount = Money::sum($parts)->formatPlain();
        $this->amountTyped = true;
        $this->figuresChanged = true;
        $this->defaultSplit($studentId, Outstanding::openCharges([$studentId])[$studentId] ?? []);
    }

    public function updatedSplit(mixed $value, ?string $key = null): void
    {
        $studentId = explode('.', (string) $key)[0];
        if (in_array($studentId, $this->studentIds(), true)) {
            $this->splitEdited[$studentId] = true;
        }
    }

    public function updatedMethod(): void
    {
        $method = PaymentMethod::tryFrom($this->method);
        if ($method === null || ! $method->needsReference()) {
            $this->bankRef = '';
            $this->warnings = [];
            $this->resetErrorBag('bankRef');
        }
        $this->keepAccountOfMethod();
        $this->checkReference();
    }

    public function updatedDepositAccount(): void
    {
        // Another account sent from a line's form is left for the save to refuse (live re-test N6).
        if ($this->lineBank === null) {
            $this->keepAccountOfMethod();
        }
        $this->checkReference();
    }

    /** Another number typed: the tick goes at once, so it is never carried to a number not yet checked (B2.2a review F3). */
    public function updatedBankRef(): void
    {
        $this->offerSameTransfer = false;
        $this->sameTransfer = false;
    }

    public function updatedReceivedOn(): void
    {
        $this->clearPostOnToday();
        // What is open depends on the day received (a plan discount's net price in time, pilot plan F2.2).
        if ($this->studentId !== null) {
            $this->recompute(fromDues: ! $this->amountTyped);
        }
    }

    /** The day typed as received, or today while it does not read as a day: what the open amounts are worked for. */
    private function receivedDay(): CarbonImmutable
    {
        return FieldInput::isDate($this->receivedOn) ? CarbonImmutable::parse($this->receivedOn) : app(SchoolClock::class)->today();
    }

    /**
     * The duplicate check, as the journal number field is left (design 5.2; Queries\DuplicateReference): the
     * receipt that already has the number on this account, as the save would refuse it; and the warnings, which
     * refuse nothing. Run again when the method or the account changes.
     */
    public function checkReference(): void
    {
        $this->resetErrorBag('bankRef');
        $this->warnings = [];
        // Another number, method or account: the tick is asked again (never carried over to another number).
        $this->offerSameTransfer = false;
        $this->sameTransfer = false;
        $method = PaymentMethod::tryFrom($this->method);
        if ($method === null || ! Str::isUuid($this->depositAccount) || trim($this->bankRef) === '') {
            return;
        }

        $finding = DuplicateReference::lookup($this->depositAccount, $method, $this->bankRef);
        if ($finding->refusal !== null) {
            $this->addError('bankRef', $finding->refusal->message());
        }
        $this->warnings = $finding->warningMessages();
        $this->offerSameTransfer = array_any($finding->warnings, fn (DuplicateWarning $warning): bool => $warning->kind === DuplicateWarningKind::Deposit);
    }

    /** Save and print (from a statement line, Save: the receipt is printed from the Reconcile screen, live re-test N7). */
    public function save(): void
    {
        $this->requirePermission(FeesPermission::PAYMENT_RECORD);
        // The statement line the form was opened from: held, refused when matched already, and matched by RecordPayment.
        $fromLine = $this->lineId === '' ? null : new BankLineSave($this->lineId);
        if ($this->figuresChanged) {
            // Enter pressed inside the amount or a part: the figures just changed, so they are shown first.
            $this->resetErrorBag();
            $this->checkedFor = $this->figures();

            return;
        }
        $this->checkedFor = null;

        $payment = $this->handleFieldErrors(function () use ($fromLine): FeePayment {
            if ($this->studentId === null) {
                throw new FieldError('search', 'fees.payments.record.choose_student');
            }
            $method = FieldInput::enum($this->method, PaymentMethod::class, new FieldError('method', 'fees.payment.method_invalid'));
            if (! FieldInput::isDate($this->receivedOn)) {
                throw new FieldError('received_on', 'fees.payments.record.date_invalid');
            }

            return app(RecordPayment::class)->handle(new RecordPaymentInput(
                $this->formId,
                CarbonImmutable::parse($this->receivedOn),
                $method,
                Str::isUuid($this->depositAccount) ? $this->depositAccount : null,
                $method->needsReference() ? $this->bankRef : null,
                null,
                null,
                $this->lines(),
                $this->postOnToday,
                $this->offerSameTransfer && $this->sameTransfer,
            ), $fromLine);
        }, fields: fn (): array => $this->lineFields($this->lineStudents()));

        if ($payment === null) {
            $this->sayIfLineDone();
            // Only a closed month the bank's date is in is answered by posting on today's date (D19, C7b).
            $this->offerPostOnTodayAfter(RecordPayment::PERIOD_CLOSED);

            return;
        }

        // Rendered and stored after the commit; a failure leaves the payment and queues a retry (the print view
        // shows the receipt from its rows meanwhile).
        app(RenderReceipt::class)->handle($payment);
        $this->dispatch('payment-saved', method: $payment->method->value, account: (string) $payment->deposit_account_id);

        session()->put(Receipt::JUST_RECORDED, $payment->id);

        // Opened from a bank line: the payment was matched to it by RecordPayment (or, a double submit of a payment
        // recorded before, now) and the Reconcile screen opens, saying so (live test M4), with Print receipt beside the
        // message for the clerk to click (live re-test N7: a tab opened as a page loads is blocked).
        $matched = $fromLine->matched ?? app(BankLines::class)->afterSave($this->lineId, PaymentRecorded::SOURCE_TYPE, $payment->id, $payment->entry_date, $payment->amount);
        if ($matched !== null) {
            NextPageDocument::flash(ReceiptLinks::print($payment), __('fees.payments.record.print_receipt', ['receipt' => $payment->receipt_no]));
            $this->finishSave($matched->status, $matched->route, $matched->parameters);

            return;
        }

        $this->dispatch('receipt-print', url: ReceiptLinks::print($payment));

        // The bank line's values were for this payment only.
        $this->reset('lineAmount', 'lineDate', 'lineReference', 'lineAccount', 'lineId', 'lineBank');
        $this->fresh();
        $this->savedPaymentId = $payment->id;
        $this->showSaved(__('fees.payments.record.saved', ['receipt' => $payment->receipt_no]));
        $this->dispatch('payment-form-reset');
    }

    /**
     * After a refused save: when the statement line the form was opened from was matched or set aside meanwhile (another
     * tab), the form says so and offers no save (live re-test N9), whatever the refusal was.
     */
    private function sayIfLineDone(): void
    {
        $this->lineDone = app(BankLines::class)->done($this->lineId);
    }

    public function render(): View
    {
        $method = PaymentMethod::tryFrom($this->method);
        $saved = $this->savedPaymentId === null ? null : FeePayment::query()->find($this->savedPaymentId);

        return view('fees::livewire.payments.record', [
            'checkAmounts' => $this->checkedFor !== null && $this->checkedFor === $this->figures(),
            'found' => $this->studentId === null ? $this->found() : [],
            'students' => $this->studentRows(),
            'siblings' => $this->studentId === null ? [] : $this->siblings(),
            'methodOptions' => $this->methodOptions(),
            'accountOptions' => $this->accountOptions(),
            'lineBankFixed' => $this->lineBank !== null,
            'lineBankName' => $this->lineBank === null ? null : $this->accountOptions()[$this->lineBank] ?? null,
            'needsReference' => $method?->needsReference() ?? true,
            'isCheque' => $method === PaymentMethod::Cheque,
            'several' => count($this->studentIds()) > 1,
            'saved' => $saved === null ? null : ['receipt' => $saved->receipt_no, 'url' => ReceiptLinks::page($saved)],
            'school' => app(CurrentSchool::class)->require()->slug,
        ])->title(__('fees.payments.record.title'));
    }

    /** The figures a save records, as one string: the amount, each part, the allocation and the students ticked. */
    private function figures(): string
    {
        return md5((string) json_encode([$this->amount, $this->shares, $this->split, $this->ticked]));
    }

    /** A clean form: a new id, nobody chosen, today's date, the clerk's last method and its account. */
    private function fresh(): void
    {
        $this->reset('search', 'highlight', 'studentId', 'ticked', 'bankRef', 'warnings', 'offerSameTransfer', 'sameTransfer', 'checkedFor');
        $this->clearAllocation();
        $this->clearPostOnToday();
        $this->formId = (string) Str::uuid7();
        $this->receivedOn = app(SchoolClock::class)->today()->toDateString();
        $this->method = $this->lastMethod()->value;
        // The account stays for the next payment while the method (the clerk's last) takes it.
        $this->keepAccountOfMethod();
        $this->resetErrorBag();
    }

    /**
     * The bank line's values the link carried, each only if the form takes it (plan M4): the account on the first
     * method that takes it when the clerk's own does not, the date, the reference (for a method that has one, then
     * checked for a duplicate as if typed) and the amount; anything else is ignored.
     */
    private function fromBankLine(): void
    {
        $account = $this->lineBank ?? $this->lineAccount;
        if (Str::isUuid($account)) {
            if (! array_key_exists($account, $this->accountOptions())) {
                foreach (array_keys(PaymentMethod::options(receivedOnly: true)) as $method) {
                    if (array_key_exists($account, app(DepositAccounts::class)->forMethod(PaymentMethod::from($method)))) {
                        $this->method = $method;
                        break;
                    }
                }
            }
            if (array_key_exists($account, $this->accountOptions())) {
                $this->depositAccount = $account;
            }
        }
        if (FieldInput::isDate($this->lineDate)) {
            $this->receivedOn = $this->lineDate;
        }
        $reference = trim($this->lineReference);
        if ($reference !== '' && mb_strlen($reference) <= FieldInput::MAX_TEXT && (PaymentMethod::tryFrom($this->method)?->needsReference() ?? false)) {
            $this->bankRef = $reference;
            $this->checkReference();
        }
        $amount = self::parsed($this->lineAmount);
        if ($amount !== null && $amount->isPositive()) {
            $this->amount = $amount->formatPlain();
        }
    }

    /** The amount, the parts and the allocation, as they are before a student is chosen. */
    private function clearAllocation(): void
    {
        $this->reset('amount', 'shares', 'split', 'splitEdited', 'amountTyped');
    }

    /**
     * What the search finds, read once a request.
     *
     * @return list<Student>
     */
    private function found(): array
    {
        if ($this->foundMemo === null || $this->foundMemo[0] !== $this->search) {
            $this->foundMemo = [$this->search, StudentLookup::find($this->search)];
        }

        return $this->foundMemo[1];
    }

    /** The method of the last payment this clerk recorded (design 7.4) by a method the form offers, else mBoB. */
    private function lastMethod(): PaymentMethod
    {
        $userId = AccessContext::current()?->userId;
        $last = $userId === null ? null : FeeCollections::received()->where('recorded_by_user_id', $userId)
            ->orderByDesc('recorded_at')->orderByDesc('id')->first();

        return $last->method ?? PaymentMethod::Mbob;
    }

    /** The account stays only if the method takes it; otherwise the method's only account, if it has one. */
    private function keepAccountOfMethod(): void
    {
        $options = $this->accountOptions();
        if (! array_key_exists($this->depositAccount, $options)) {
            $this->depositAccount = count($options) === 1 ? (string) array_key_first($options) : '';
        }
    }

    /**
     * The money accounts RecordPayment takes for the method (C7a ruling: a transfer or cheque into a bank account,
     * cash into cash on hand, never petty cash), by id.
     *
     * @return array<string, string>
     */
    private function accountOptions(): array
    {
        $options = $this->accountsMemo[$this->method] ??= app(DepositAccounts::class)->forMethod(PaymentMethod::tryFrom($this->method));

        // From a statement line, its bank only (live re-test N6).
        return $this->lineBank === null ? $options : array_intersect_key($options, [$this->lineBank => true]);
    }

    /**
     * The methods offered: every method a payment is received by, or from a statement line only those that pay into
     * its bank (live re-test N6), so the clerk is never offered one the save would refuse.
     *
     * @return array<string, string>
     */
    private function methodOptions(): array
    {
        $options = PaymentMethod::options(receivedOnly: true);
        if ($this->lineBank === null) {
            return $options;
        }

        return array_filter($options, fn (string $method): bool => array_key_exists((string) $this->lineBank, app(DepositAccounts::class)->forMethod(PaymentMethod::from($method))), ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> the students on the form: the one chosen, then the siblings ticked, in name order */
    private function studentIds(): array
    {
        if ($this->studentId === null) {
            return [];
        }
        $ticked = array_map(fn (Student $sibling): string => $sibling->id, array_filter($this->siblings(), fn (Student $sibling): bool => in_array($sibling->id, $this->ticked, true)));

        return [$this->studentId, ...array_values($ticked)];
    }

    /** @return list<Student> the students who share a guardian with the one chosen, read once a request */
    private function siblings(): array
    {
        if ($this->studentId === null) {
            return [];
        }
        if ($this->siblingsMemo === null || $this->siblingsMemo[0] !== $this->studentId) {
            $this->siblingsMemo = [$this->studentId, StudentLookup::siblings($this->studentId)];
        }

        return $this->siblingsMemo[1];
    }

    /**
     * The amount (from what the students owe, with $fromDues), each student's part, and each allocation in the
     * default order (D15).
     */
    private function recompute(bool $fromDues): void
    {
        $ids = $this->studentIds();
        $open = $this->openCharges($ids);
        $totals = Outstanding::totals($open, $this->receivedDay());
        $owed = [];
        foreach ($ids as $id) {
            $owed[$id] = $totals[$id] ?? Money::zero();
        }
        if ($fromDues) {
            $this->amount = Money::sum($owed)->formatPlain();
        }

        $left = self::parsed($this->amount) ?? Money::zero();
        $parts = [];
        foreach ($ids as $id) {
            $parts[$id] = $left->min($owed[$id]);
            $left = $left->minus($parts[$id]);
        }
        if ($ids !== []) {
            $parts[$ids[0]] = $parts[$ids[0]]->plus($left);
        }

        $this->shares = array_map(fn (Money $part): string => $part->formatPlain(), $parts);
        $this->split = [];
        $this->splitEdited = [];
        foreach ($ids as $id) {
            $this->defaultSplit($id, $open[$id] ?? []);
        }
    }

    /** @param  list<OpenCharge>  $open  the student's open charges */
    private function defaultSplit(string $studentId, array $open): void
    {
        $part = self::parsed($this->shares[$studentId] ?? '') ?? Money::zero();
        $allocated = [];
        foreach (Allocator::allocate($part, $open, $this->receivedDay())->allocations as $allocation) {
            $allocated[$allocation['chargeId']] = $allocation['amount'];
        }
        $split = [];
        foreach ($open as $charge) {
            $split[$charge->chargeId] = ($allocated[$charge->chargeId] ?? Money::zero())->formatPlain();
        }
        $this->split[$studentId] = $split;
        $this->splitEdited[$studentId] = false;
    }

    /** @return list<array{chargeId: string, amount: Money}> the split typed for the student, charges at nothing left out */
    private function typedSplit(string $studentId): array
    {
        $split = [];
        foreach (array_keys($this->split[$studentId] ?? []) as $chargeId) {
            $amount = $this->moneyOrNull("split.{$studentId}.{$chargeId}");
            if ($amount !== null && $amount->isPositive()) {
                $split[] = ['chargeId' => (string) $chargeId, 'amount' => $amount];
            }
        }

        return $split;
    }

    /**
     * The students on the payment, in the form's order: those on the form, less a ticked sibling whose part is
     * nothing (one typed so that it cannot be read stays, so its refusal shows under it).
     *
     * @return list<string>
     */
    private function lineStudents(): array
    {
        $ids = $this->studentIds();
        if (count($ids) === 1) {
            return $ids;
        }

        return array_values(array_filter($ids, fn (string $id): bool => $id === $this->studentId || ! (self::parsed($this->shares[$id] ?? '')?->isZero() ?? false)));
    }

    /**
     * The payment's lines: each student's part (the amount, for one student), with the split typed once the clerk
     * changed the allocation, else none (the default order under RecordPayment's locks). Inside handleFieldErrors():
     * an amount that cannot be read is refused under its field.
     *
     * @return list<PaymentLineInput>
     */
    private function lines(): array
    {
        $students = $this->lineStudents();

        return array_map(fn (string $id): PaymentLineInput => new PaymentLineInput(
            $id,
            count($this->studentIds()) === 1 ? $this->money('amount') : $this->money("shares.{$id}"),
            ($this->splitEdited[$id] ?? false) ? $this->typedSplit($id) : null,
        ), $students);
    }

    /**
     * Where RecordPayment's line refusals show (`lines.N.*`, N the line's place among $lineStudents): the amount,
     * or the student's part when there are several, and the rest under the student's allocation.
     *
     * @param  list<string>  $lineStudents
     * @return array<string, string>
     */
    private function lineFields(array $lineStudents): array
    {
        // A refusal of the lines as a whole goes over the form (the search box is not shown once a student is chosen).
        $fields = ['lines' => 'formError', 'deposit_account_id' => 'depositAccount'];
        foreach ($lineStudents as $index => $id) {
            $fields["lines.{$index}.amount"] = count($this->studentIds()) === 1 ? 'amount' : "shares.{$id}";
            $fields["lines.{$index}.student_id"] = "split.{$id}";
            $fields["lines.{$index}.allocation"] = "split.{$id}";
        }

        return $fields;
    }

    /**
     * Outstanding::openCharges() of $ids, read once a request for the same students (recompute() and the render).
     *
     * @param  list<string>  $ids
     * @return array<string, list<OpenCharge>>
     */
    private function openCharges(array $ids): array
    {
        $key = implode(',', $ids);
        if ($this->openMemo === null || $this->openMemo[0] !== $key) {
            $this->openMemo = [$key, Outstanding::openCharges($ids)];
        }

        return $this->openMemo[1];
    }

    /**
     * The students on the form with their open charges, each with what it owes and its allocation field, and what the
     * student already holds in advance and may use (null: nothing; review I1, so the clerk sees it before taking more).
     * Beside what is owed, while an offer is live on the day received, that it is the price with the plan discount, in
     * the deposit release form's words (PlanDiscountOffers::owedNowHint(); pilot browser test, Major 8).
     *
     * @return list<array{id: string, name: string, admissionNo: string, owed: string, owedHint: string|null, held: string|null, charges: list<array{id: string, description: string, due: string, owed: string, writeOff: string|null}>, advance: string|null}>
     */
    private function studentRows(): array
    {
        $ids = $this->studentIds();
        if ($ids === []) {
            return [];
        }
        $open = $this->openCharges($ids);
        $day = $this->receivedDay();
        $totals = Outstanding::totals($open, $day);
        $held = Outstanding::usableAdvance($ids);
        $offers = PlanDiscountOffers::byStudentOf($open, $day);
        $writeOffs = $this->writeOffsWaiting($open);
        $students = [];
        foreach ([Student::query()->find($this->studentId), ...$this->siblings()] as $student) {
            if ($student !== null) {
                $students[$student->id] = $student;
            }
        }

        $rows = [];
        foreach ($ids as $id) {
            $student = $students[$id] ?? null;
            if ($student === null) {
                continue;
            }
            $charges = $open[$id] ?? [];
            usort($charges, fn (OpenCharge $a, OpenCharge $b): int => [$a->dueOn->toDateString(), $a->headPosition, $a->chargeId] <=> [$b->dueOn->toDateString(), $b->headPosition, $b->chargeId]);
            $rows[] = [
                'id' => $id,
                'name' => $student->fullName(),
                'admissionNo' => $student->admission_no,
                'owed' => ($totals[$id] ?? Money::zero())->format(),
                'owedHint' => PlanDiscountOffers::owedNowHint($offers, $id),
                'held' => isset($held[$id]) ? $held[$id]->format() : null,
                'charges' => array_map(fn (OpenCharge $charge): array => [
                    'id' => $charge->chargeId,
                    'description' => $charge->description,
                    'due' => $charge->dueOn->translatedFormat(Column::DATE_FORMAT),
                    'owed' => $charge->openFor($day)->format(),
                    'writeOff' => $writeOffs[$charge->chargeId] ?? null,
                ], $charges),
                'advance' => $this->advanceOf($id),
            ];
        }

        return $rows;
    }

    /**
     * The write-offs waiting for the principal on the open charges, worded by charge id (pilot browser test, minor 18):
     * the clerk sees one before taking money for the charge.
     *
     * @param  array<string, list<OpenCharge>>  $open
     * @return array<string, string>
     */
    private function writeOffsWaiting(array $open): array
    {
        $ids = [];
        foreach ($open as $charges) {
            array_push($ids, ...array_map(fn (OpenCharge $charge): string => $charge->chargeId, $charges));
        }
        if ($ids === []) {
            return [];
        }
        $waiting = [];
        foreach (FeeAdjustmentRequest::query()->whereIn('fee_charge_id', $ids)->where('kind', AdjustmentKind::WriteOff)->where('status', AdjustmentRequestStatus::Submitted)->get() as $request) {
            $waiting[$request->fee_charge_id] = (string) __('fees.payments.record.write_off_waiting', ['amount' => $request->amount->format()]);
        }

        return $waiting;
    }

    /** What of the student's part the allocation typed leaves to advance, or null when it cannot be read. */
    private function advanceOf(string $studentId): ?string
    {
        $part = self::parsed($this->shares[$studentId] ?? '');
        if ($part === null) {
            return null;
        }
        $split = [];
        foreach ($this->split[$studentId] ?? [] as $typed) {
            $amount = self::parsed($typed);
            if ($amount === null) {
                return null;
            }
            $split[] = $amount;
        }
        $allocated = Money::sum($split);

        return $allocated->compare($part) > 0 ? null : $part->minus($allocated)->format();
    }

    /** An amount typed, or null when blank or unreadable. */
    private static function parsed(string $typed): ?Money
    {
        $typed = trim($typed);
        if ($typed === '') {
            return null;
        }

        try {
            return Money::parse($typed);
        } catch (InvalidAmount) {
            return null;
        }
    }
}
