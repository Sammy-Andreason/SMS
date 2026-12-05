<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Suppliers;

use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Support\SupplierAccounts;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/payables/suppliers/new` and `/payables/suppliers/{supplier}/edit`: a supplier's name, tax number, contacts, bank
 * details, default expense account and payment terms, saved through SaveSupplier (payables.supplier.manage,
 * re-checked on save).
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['default_expense_account_id' => 'defaultExpenseAccount'];

    #[Locked]
    public ?string $recordId = null;

    public string $name = '';

    public string $taxNo = '';

    public string $phone = '';

    public string $email = '';

    public string $bankName = '';

    public string $bankAccountNo = '';

    /** An expense account id, or '' for none. */
    public string $defaultExpenseAccount = '';

    /** Whole days, as typed. */
    public string $paymentTermsDays = '0';

    public function mount(?Supplier $supplier = null): void
    {
        $this->requirePermission(PayablesPermission::SUPPLIER);

        if ($supplier?->exists) {
            $this->recordId = $supplier->id;
            $this->name = $supplier->name;
            $this->taxNo = $supplier->tax_no ?? '';
            $this->phone = $supplier->phone ?? '';
            $this->email = $supplier->email ?? '';
            $this->bankName = $supplier->bank_name ?? '';
            $this->bankAccountNo = $supplier->bank_account_no ?? '';
            $this->defaultExpenseAccount = $supplier->default_expense_account_id ?? '';
            $this->paymentTermsDays = (string) $supplier->payment_terms_days;
        }
    }

    public function save(): void
    {
        $this->requirePermission(PayablesPermission::SUPPLIER);
        $supplier = $this->recordId === null ? null : Supplier::query()->whereKey($this->recordId)->firstOrFail();
        $terms = trim($this->paymentTermsDays);

        $saved = $this->handleFieldErrors(fn (): Supplier => app(SaveSupplier::class)->handle($supplier, [
            'name' => $this->name,
            'tax_no' => $this->taxNo,
            'phone' => $this->phone,
            'email' => $this->email,
            'bank_name' => $this->bankName,
            'bank_account_no' => $this->bankAccountNo,
            'default_expense_account_id' => $this->defaultExpenseAccount === '' ? null : $this->defaultExpenseAccount,
            // A whole number as typed; anything else goes to the Action as typed, which refuses it.
            'payment_terms_days' => match (true) {
                $terms === '' => 0,
                ctype_digit($terms) && strlen($terms) <= 3 => (int) $terms,
                default => $terms,
            },
        ]), fields: self::FIELDS);

        if ($saved !== null) {
            $this->finishSave(__('payables.suppliers.saved', ['name' => $saved->name]), 'payables.suppliers');
        }
    }

    public function render(): View
    {
        $title = $this->recordId === null ? __('payables.suppliers.add') : __('payables.suppliers.edit', ['name' => $this->name]);

        return view('payables::livewire.suppliers.form', [
            'title' => $title,
            'accounts' => app(SupplierAccounts::class)->expenseOptions(),
            'backUrl' => route('payables.suppliers', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }
}
