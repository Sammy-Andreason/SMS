<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire;

use App\Modules\Payables\Actions\RecordOpeningBill;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Queries\SupplierOptions;
use App\Modules\Payables\Support\OpeningBillsLock;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/payables/opening-bills` (design 3.16, 7.2; D46; plan E2b): the bills the school still owed its suppliers in the old
 * books on the switch-over date, each with what it still owes, and a form to record another (supplier, their number,
 * the bill date before the switch-over, when it is due, the amount owed, what it was for; RecordOpeningBill). Read only
 * once the switch-over month is closed, or before Books setup. The Ledger's opening check links here from the accounts
 * payable row. payables.bill.manage.
 */
#[Layout('ui::layouts.school')]
class OpeningBills extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['supplier_id' => 'supplier'];

    /** This form's own id (RecordOpeningBill's $id): a resend records nothing twice; a new one after each save. */
    #[Locked]
    public string $formId = '';

    /** A supplier id, or '' while none is chosen. Named without `Id`: picked, not a bound record. */
    public string $supplier = '';

    public string $supplierBillNo = '';

    public string $billDate = '';

    public string $dueOn = '';

    public string $amount = '';

    public string $description = '';

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $this->formId = (string) Str::uuid7();
    }

    /** Records the opening bill typed, then clears the form for the next one. */
    public function save(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);

        $bill = $this->handleFieldErrors(fn (): Bill => app(RecordOpeningBill::class)->handle(
            $this->supplier,
            $this->supplierBillNo,
            CarbonImmutable::parse(FieldInput::requiredDate($this->billDate, new FieldError('billDate', 'payables.bill.date_invalid'))),
            CarbonImmutable::parse(FieldInput::requiredDate($this->dueOn, new FieldError('dueOn', 'payables.bill.date_invalid'))),
            $this->money('amount'),
            $this->description,
            $this->formId,
        ), fields: self::FIELDS);

        if ($bill !== null) {
            $this->reset('supplier', 'supplierBillNo', 'billDate', 'dueOn', 'amount', 'description');
            $this->formId = (string) Str::uuid7();
            session()->flash('status', __('payables.opening.saved'));
        }
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $school = app(CurrentSchool::class)->require();
        $lock = app(OpeningBillsLock::class);
        $switchOver = $lock->switchOver();
        $bills = BillReads::withPaid(Bill::query()->where('is_opening', true)->with(['supplier', 'confirmer']))->orderBy('bill_date')->orderBy('id')->get();
        $standing = $bills->filter(fn (Bill $bill): bool => $bill->status !== BillStatus::Void);

        return view('payables::livewire.opening-bills', [
            'switchOver' => $switchOver?->format('j M Y'),
            'locked' => $lock->isLocked(),
            'suppliers' => app(SupplierOptions::class)->live(),
            'rows' => array_values($bills->map(fn (Bill $bill): array => [
                'id' => $bill->id,
                'url' => route('payables.bills.show', ['school' => $school, 'bill' => $bill]),
                'supplier' => $bill->supplier->name,
                'number' => $bill->supplier_bill_no ?? '',
                'billDate' => $bill->bill_date->format('j M Y'),
                'dueOn' => $bill->due_on->format('j M Y'),
                'description' => $bill->description,
                'amount' => $bill->total_amount->format(),
                'owed' => BillReads::owedOn($bill)?->format() ?? '',
                'void' => $bill->status === BillStatus::Void,
                // Above the limit: waiting to be confirmed before it is paid, or who confirmed it (review I1).
                'waiting' => $bill->awaitsConfirmation(),
                'confirmedBy' => $bill->confirmer?->display_name,
            ])->all()),
            'total' => Money::sum(array_values($standing->map(fn (Bill $bill): Money => $bill->total_amount)->all()))->format(),
        ])->title(__('payables.opening.title'));
    }
}
