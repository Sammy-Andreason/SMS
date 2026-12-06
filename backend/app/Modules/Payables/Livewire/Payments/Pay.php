<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Payments;

use App\Modules\Payables\Actions\PayBills;
use App\Modules\Payables\Documents\VoucherPdf;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\PayMethod;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Queries\SupplierOptions;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\OffersPostOnToday;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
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
 */
#[Layout('ui::layouts.school')]
class Pay extends Component
{
    use HandlesFieldErrors, OffersPostOnToday, RequiresPermission;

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

    /** @var array<string, list<array{bill: Bill, owed: Money}>> this request's owing bills, by supplier id (owing()) */
    private array $owing = [];

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::BILL_PAY);
        $this->formId = (string) Str::uuid7();
        $this->paidOn = app(SchoolClock::class)->today()->toDateString();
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
        if ($method === null || ! array_key_exists($this->account, app(PaymentAccounts::class)->forMethod($method))) {
            $this->account = '';
        }
        if ($method === PayMethod::Cash) {
            $this->reference = '';
        }
    }

    /** Save and print. */
    public function save(): void
    {
        $this->requirePermission(PayablesPermission::BILL_PAY);

        $bills = $this->keepOfferedBills();
        $payment = $this->handleFieldErrors(function () use ($bills): BillPayment {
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
            );
        }, fields: fn (): array => ['paid_from_account_id' => 'account', ...array_combine(
            array_map(fn (string $id): string => "bills.{$id}.amount", array_keys($bills)),
            array_map(fn (string $id): string => "bills.{$id}.amount", array_keys($bills)),
        )]);

        if ($payment === null) {
            // Only a closed month the paid date is in is answered by posting on today's date (design 5.4).
            $this->offerPostOnTodayAfter(PayBills::PERIOD_CLOSED);

            return;
        }

        // The payment's page opens its voucher once, to print (Show::JUST_PAID).
        session()->flash(Show::JUST_PAID, $payment->id);
        $this->finishSave(__('payables.pay.saved', ['voucher' => $payment->voucher_no]), 'payables.payments.show', ['payment' => $payment->id]);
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
            'methodOptions' => PayMethod::options(),
            'accountOptions' => $method === null ? [] : app(PaymentAccounts::class)->forMethod($method),
            'needsReference' => $method?->needsReference() ?? true,
            'total' => $this->total($bills),
            'backUrl' => route('payables.payments', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('payables.pay.title'));
    }

    /**
     * The chosen supplier's bills that still owe something, with what each owes (BillReads::owingOf), read once per
     * request: the update hooks and render() share it. Not a Livewire property, so the snapshot stays small.
     *
     * @return list<array{bill: Bill, owed: Money}>
     */
    private function owing(): array
    {
        if (! Str::isUuid($this->supplier)) {
            return [];
        }

        // An opening bill still waiting for another approver to confirm it is not offered (PayBills refuses it): the
        // page counts it instead (waitingConfirmation()).
        return $this->owing[$this->supplier] ??= array_values(array_filter(BillReads::owingOf($this->supplier), fn (array $row): bool => ! $row['bill']->awaitsConfirmation()));
    }

    /** How many of the chosen supplier's owing bills are opening bills waiting to be confirmed (not offered). */
    private function waitingConfirmation(): int
    {
        return Str::isUuid($this->supplier) ? count(array_filter(BillReads::owingOf($this->supplier), fn (array $row): bool => $row['bill']->awaitsConfirmation())) : 0;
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
