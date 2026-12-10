<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Payments;

use App\Modules\Payables\Actions\Input\CheckedBillPayment;
use App\Modules\Payables\Actions\PayBills;
use App\Modules\Payables\Documents\VoucherPdf;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\PayMethod;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Queries\SupplierOptions;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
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
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/payables/pay` (design 3.9, 7.2; plan E3): Pay bills. Pick a supplier; their approved bills that still owe something
 * are listed, oldest due first, with what each owes and when it is due, a tick and an amount each (ticking fills what it
 * owes; a part may be typed). Then the method, the money account it leaves (of the method's kind), the transfer or cheque
 * number, tax deducted (D39: an amount typed) and the day it was paid. Save and print records it (PayBills, its voucher
 * stored after the commit) and opens the payment's page, which downloads the voucher PDF once, to print. A paid day in a closed month
 * is refused, then "Post on today's date instead" is offered (design 5.4). The supplier's bank is shown by its account's
 * last four characters only. The form's id is made when it opens (design 5.3), so a double submit records one payment.
 * payables.bill.pay: the accountant's.
 *
 * Opened from a bank line (Banking's Reconcile screen, plan M4, through the `bankLineLinks` registry: Payables imports
 * no Banking), the query may carry the line's `amount`, `date`, `reference` and `account` (the bank's ledger account
 * id): the date, the reference and the account (on the first method that takes it) are starting values, each taken
 * only if the form would take it; the amount is shown as a hint, as the bills ticked make the amount. Nothing is paid
 * without the accountant's Save. A line it may still match fixes the account to the line's own bank, whatever the
 * link's `account` says: the only account offered, and the only one PayBills takes (live re-test N6), shown as words
 * with "From the statement line" (N8); the save is Save, not Save and print, and the voucher is printed from the
 * Reconcile screen (N7). A line matched or set aside already (the browser's Back after a save from it) is said to be,
 * with a link back to Reconcile, and the form is not offered; PayBills refuses such a line under its lock too (N9).
 */
#[Layout('ui::layouts.school')]
class Pay extends Component
{
    use HandlesFieldErrors, OffersPostOnToday, RequiresPermission;

    /** How long Print voucher's signed link on the Reconcile screen lasts (live re-test N7). */
    private const int VOUCHER_LINK_MINUTES = 60;

    /** The payment's id, made when the form opens (design 5.3). */
    #[Locked]
    public string $formId = '';

    public string $supplier = '';

    /**
     * By bill id: ticked, and the amount to pay. The browser can send anything here, so it is read only through
     * keepOfferedBills(), which keeps the rows the screen offers in this shape.
     *
     * @var array<array-key, mixed>
     */
    public array $bills = [];

    public string $method = 'bank_transfer';

    /** The money account it leaves (an id, chosen from those offered; the Action checks it). */
    public string $account = '';

    public string $reference = '';

    public string $withheld = '';

    public string $paidOn = '';

    /** The bank line's amount, as the link carries it (plan M4): shown as a hint only. */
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
     * the link's `account`), the only account offered and the only one PayBills takes (live re-test N6).
     */
    #[Locked]
    public ?string $lineBank = null;

    /**
     * Opened from a line matched or set aside already (the browser's Back after a save from it, or another tab): the
     * address of its Reconcile screen. The form then says so and offers no save (live re-test N9).
     */
    #[Locked]
    public ?string $lineDone = null;

    /** @var array<string, list<array{bill: Bill, owed: Money}>> this request's owing bills, waiting ones too, by supplier id (owingAll()) */
    private array $owing = [];

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::BILL_PAY);
        $this->formId = (string) Str::uuid7();
        $this->paidOn = app(SchoolClock::class)->today()->toDateString();
        $this->lineBank = app(BankLines::class)->bankOf($this->lineId);
        $this->lineDone = $this->lineBank === null ? app(BankLines::class)->done($this->lineId) : null;
        if ($this->lineDone === null) {
            $this->fromBankLine();
        }
    }

    /**
     * The bank line's values the link carried, each only if the form takes it (plan M4): the account on the first method
     * that takes it, the date, and the reference for a method that has one; anything else is ignored.
     */
    private function fromBankLine(): void
    {
        $account = $this->lineBank ?? $this->lineAccount;
        if (Str::isUuid($account)) {
            foreach (PayMethod::cases() as $method) {
                if (array_key_exists($account, app(PaymentAccounts::class)->forMethod($method))) {
                    $this->method = $method->value;
                    $this->account = $account;
                    break;
                }
            }
        }
        if (FieldInput::isDate($this->lineDate)) {
            $this->paidOn = $this->lineDate;
        }
        $reference = trim($this->lineReference);
        if ($reference !== '' && mb_strlen($reference) <= CheckedBillPayment::REFERENCE_MAX && (PayMethod::tryFrom($this->method)?->needsReference() ?? false)) {
            $this->reference = $reference;
        }
    }

    /** The bank line's amount, for the hint, when the link carried one above nothing. */
    private function lineAmountShown(): ?string
    {
        try {
            $amount = trim($this->lineAmount) === '' ? null : Money::parse(trim($this->lineAmount));
        } catch (InvalidAmount) {
            return null;
        }

        return $amount !== null && $amount->isPositive() ? $amount->format() : null;
    }

    /** Another supplier: their bills, none ticked. */
    public function updatedSupplier(): void
    {
        $this->bills = [];
        foreach ($this->owing() as $row) {
            $this->bills[$row['bill']->id] = ['pay' => false, 'amount' => ''];
        }
    }

    /**
     * A bill ticked with no amount yet is filled with what it owes; one unticked is cleared. An update to the whole
     * array ($key null), sent by hand, keeps only what the screen offers (E4 re-review N2).
     */
    public function updatedBills(mixed $value, ?string $key = null): void
    {
        // A key the screen never offered (sent by hand, a real id or not) is dropped: only the supplier's owing bills are.
        $bills = $this->keepOfferedBills();
        [$billId, $field] = array_pad(explode('.', (string) $key, 2), 2, '');
        if ($field !== 'pay' || ! isset($bills[$billId])) {
            return;
        }
        if ($value !== true) {
            $bills[$billId]['amount'] = '';
        } elseif (trim($bills[$billId]['amount']) === '') {
            $owed = array_values(array_filter($this->owing(), fn (array $row): bool => $row['bill']->id === $billId))[0]['owed'] ?? null;
            $bills[$billId]['amount'] = $owed?->formatShort() ?? '';
        }
        $this->bills = $bills;
    }

    /** Another method: an account of another kind is no longer offered. */
    public function updatedMethod(): void
    {
        $method = PayMethod::tryFrom($this->method);
        $offered = $this->accountOptions($method);
        if (! array_key_exists($this->account, $offered)) {
            // From a statement line, its bank stays when the method takes it (live re-test N6).
            $this->account = $this->lineBank !== null && array_key_exists($this->lineBank, $offered) ? $this->lineBank : '';
        }
        if ($method === PayMethod::Cash) {
            $this->reference = '';
        }
    }

    /** Save and print (from a statement line, Save: the voucher is printed from the Reconcile screen, live re-test N7). */
    public function save(): void
    {
        $this->requirePermission(PayablesPermission::BILL_PAY);
        // The statement line the form was opened from: held, refused when matched already, and matched by PayBills.
        $fromLine = $this->lineId === '' ? null : new BankLineSave($this->lineId);

        $bills = $this->keepOfferedBills();
        $fields = fn (): array => ['paid_from_account_id' => 'account', ...array_combine(
            array_map(fn (string $id): string => "bills.{$id}.amount", array_keys($bills)),
            array_map(fn (string $id): string => "bills.{$id}.amount", array_keys($bills)),
        )];
        // Every field left out or typed wrong is marked at once (live test M8), with the messages PayBills gives.
        $checks = [
            fn () => Str::isUuid($this->supplier) || throw new FieldError('supplier', 'payables.pay.choose_supplier'),
            fn () => Str::isUuid($this->account) || throw new FieldError('paid_from_account_id', 'payables.payment.account_invalid'),
            fn () => FieldInput::isDate($this->paidOn) || throw new FieldError('paid_on', 'payables.pay.date_invalid'),
            fn () => PayMethod::tryFrom($this->method)?->needsReference() !== true || trim($this->reference) !== '' || throw new FieldError('reference', 'payables.payment.reference_required'),
            fn () => $this->moneyOrNull('withheld'),
        ];
        foreach ($bills as $billId => $row) {
            if ($row['pay']) {
                $checks[] = fn () => $this->money("bills.{$billId}.amount");
            }
        }
        if (! $this->checkAll($checks, $fields)) {
            $this->sayIfLineDone();

            return;
        }

        $payment = $this->handleFieldErrors(function () use ($bills, $fromLine): BillPayment {
            if (! Str::isUuid($this->supplier)) {
                throw new FieldError('supplier', 'payables.pay.choose_supplier');
            }
            $amounts = [];
            foreach ($bills as $billId => $row) {
                if ($row['pay']) {
                    $amounts[(string) $billId] = $this->money("bills.{$billId}.amount");
                }
            }
            $method = FieldInput::enum($this->method, PayMethod::class, new FieldError('method', 'payables.payment.method_invalid'));
            if (! Str::isUuid($this->account)) {
                throw new FieldError('paid_from_account_id', 'payables.payment.account_invalid');
            }
            if (! FieldInput::isDate($this->paidOn)) {
                throw new FieldError('paid_on', 'payables.pay.date_invalid');
            }

            return app(PayBills::class)->handle(
                $this->formId,
                $this->supplier,
                $amounts,
                $method,
                $this->account,
                $method->needsReference() ? $this->reference : null,
                CarbonImmutable::parse($this->paidOn),
                $this->moneyOrNull('withheld') ?? Money::zero(),
                $this->postOnToday,
                $fromLine,
            );
        }, fields: $fields);

        if ($payment === null) {
            $this->sayIfLineDone();
            // Only a closed month the paid date is in is answered by posting on today's date (design 5.4).
            $this->offerPostOnTodayAfter(PayBills::PERIOD_CLOSED);

            return;
        }

        // Opened from a bank line: the payment was matched to it by PayBills (or, a double submit of a payment recorded
        // before, now) and the Reconcile screen opens, saying so (live test M4).
        $matched = $fromLine->matched ?? app(BankLines::class)->afterSave($this->lineId, BillPaymentRecorded::SOURCE_TYPE, $payment->id, $payment->entry_date, $payment->amount);
        if ($matched !== null) {
            // Print voucher beside the message, for the accountant to click (live re-test N7: a tab opened as a page loads
            // is blocked); signed for an hour, as the screen may stay open a while. One not stored yet (PayBills queued its
            // retry) is opened from the payment's page instead.
            $voucher = $payment->refresh()->voucher_file_id === null ? null : StoredFile::query()->find($payment->voucher_file_id);
            NextPageDocument::flash(...($voucher === null
                ? [route('payables.payments.show', ['school' => app(CurrentSchool::class)->require(), 'payment' => $payment->id]), __('payables.pay.open_voucher', ['voucher' => $payment->voucher_no])]
                : [app(FileStore::class)->temporaryUrl($voucher, self::VOUCHER_LINK_MINUTES, inline: true), __('payables.pay.print_voucher', ['voucher' => $payment->voucher_no])]));
            $this->finishSave($matched->status, $matched->route, $matched->parameters);

            return;
        }

        // The payment's page opens its voucher once, to print (Show::JUST_PAID).
        session()->flash(Show::JUST_PAID, $payment->id);
        $this->finishSave(__('payables.pay.saved', ['voucher' => $payment->voucher_no]), 'payables.payments.show', ['payment' => $payment->id]);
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
        $this->requirePermission(PayablesPermission::BILL_PAY);
        $bills = $this->keepOfferedBills();
        $method = PayMethod::tryFrom($this->method);
        $supplier = Str::isUuid($this->supplier) ? Supplier::query()->find($this->supplier) : null;
        $rows = [];
        if ($supplier !== null) {
            foreach ($this->owing() as $row) {
                $bill = $row['bill'];
                $rows[] = [
                    'id' => $bill->id,
                    'number' => $bill->supplier_bill_no ?? __('payables.bill.no_number'),
                    'date' => $bill->bill_date->format('j M Y'),
                    'dueOn' => $bill->due_on->format('j M Y'),
                    'overdue' => $bill->due_on->lt(app(SchoolClock::class)->today()),
                    'description' => $bill->description,
                    'owed' => $row['owed']->format(),
                    'url' => route('payables.bills.show', ['school' => app(CurrentSchool::class)->require(), 'bill' => $bill]),
                ];
            }
        }

        return view('payables::livewire.payments.pay', [
            'suppliers' => app(SupplierOptions::class)->live(),
            'rows' => $rows,
            'waitingConfirmation' => $this->waitingConfirmation(),
            'bank' => $supplier === null ? null : VoucherPdf::bankOf($supplier->bank_name, $supplier->account_no_last4),
            'methodOptions' => $this->lineBank === null ? PayMethod::options() : array_filter(PayMethod::options(), fn (string $value): bool => $this->accountOptions(PayMethod::from($value)) !== [], ARRAY_FILTER_USE_KEY),
            'accountOptions' => $this->accountOptions($method),
            'lineBankFixed' => $this->lineBank !== null,
            'lineBankName' => $this->lineBank === null ? null : $this->accountOptions($method)[$this->lineBank] ?? null,
            'needsReference' => $method?->needsReference() ?? true,
            'total' => $this->total($bills),
            'bankLineAmount' => $this->lineAmountShown(),
            'backUrl' => route('payables.payments', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('payables.pay.title'));
    }

    /**
     * The money accounts offered for $method (of its kind), or from a statement line its bank only, when the method
     * takes it (live re-test N6).
     *
     * @return array<string, string>
     */
    private function accountOptions(?PayMethod $method): array
    {
        $options = $method === null ? [] : app(PaymentAccounts::class)->forMethod($method);

        return $this->lineBank === null ? $options : array_intersect_key($options, [$this->lineBank => true]);
    }

    /**
     * The chosen supplier's bills that still owe something, with what each owes (BillReads::owingOf), read once per
     * request: the update hooks and render() share it. Not a Livewire property, so the snapshot stays small.
     *
     * @return list<array{bill: Bill, owed: Money}>
     */
    private function owing(): array
    {
        // An opening bill still waiting for another approver to confirm it is not offered (PayBills refuses it): the
        // page counts it instead (waitingConfirmation()).
        return array_values(array_filter($this->owingAll(), fn (array $row): bool => ! $row['bill']->awaitsConfirmation()));
    }

    /** How many of the chosen supplier's owing bills are opening bills waiting to be confirmed (not offered). */
    private function waitingConfirmation(): int
    {
        return count(array_filter($this->owingAll(), fn (array $row): bool => $row['bill']->awaitsConfirmation()));
    }

    /**
     * Every bill of the chosen supplier that still owes something, waiting ones too (BillReads::owingOf), read once per
     * request (F1 re-review m2).
     *
     * @return list<array{bill: Bill, owed: Money}>
     */
    private function owingAll(): array
    {
        return Str::isUuid($this->supplier) ? $this->owing[$this->supplier] ??= BillReads::owingOf($this->supplier) : [];
    }

    /**
     * `bills` as the screen offers it, whatever a hand-made update sent (E4 re-review N2): only the chosen supplier's
     * owing bills, each a row with a ticked flag and an amount as text; any other key or shape is dropped or read as
     * unticked and blank.
     *
     * @return array<string, array{pay: bool, amount: string}>
     */
    private function keepOfferedBills(): array
    {
        $offered = array_map(fn (array $row): string => $row['bill']->id, $this->owing());
        $kept = [];
        foreach ($this->bills as $billId => $row) {
            if (in_array((string) $billId, $offered, true)) {
                $kept[(string) $billId] = [
                    'pay' => is_array($row) && ($row['pay'] ?? null) === true,
                    'amount' => is_array($row) && is_string($row['amount'] ?? null) ? $row['amount'] : '',
                ];
            }
        }
        $this->bills = $kept;

        return $kept;
    }

    /**
     * What leaves the account as typed so far: the ticked amounts less the tax deducted; blank while one cannot be read.
     *
     * @param  array<string, array{pay: bool, amount: string}>  $bills
     */
    private function total(array $bills): string
    {
        try {
            $sum = Money::zero();
            foreach ($bills as $row) {
                if ($row['pay'] && trim($row['amount']) !== '') {
                    $sum = $sum->plus(Money::parse(trim($row['amount'])));
                }
            }
            $withheld = trim($this->withheld) === '' ? Money::zero() : Money::parse(trim($this->withheld));

            return $withheld->compare($sum) >= 0 ? Money::zero()->format() : $sum->minus($withheld)->format();
        } catch (InvalidAmount) {
            return '';
        }
    }
}
