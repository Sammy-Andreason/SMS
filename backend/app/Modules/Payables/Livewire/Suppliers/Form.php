<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Suppliers;

use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Support\SupplierAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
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
 * re-checked on save). The bank account number held is never sent to the browser: the form shows its last four
 * characters, a blank field keeps it, and a tick removes it.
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

    /** A new number as typed; never filled from the record (the number stays out of the browser), blank keeps it. */
    public string $bankAccountNo = '';

    /** Ticked: the number held is removed. */
    public bool $clearBankAccountNo = false;

    /** The last four characters of the number held, for "ending 6789"; null when none. */
    #[Locked]
    public ?string $accountNoLast4 = null;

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
            $this->accountNoLast4 = $supplier->account_no_last4;
            $this->defaultExpenseAccount = $supplier->default_expense_account_id ?? '';
            $this->paymentTermsDays = (string) $supplier->payment_terms_days;
        }
    }

    public function save(): void
    {
        $this->requirePermission(PayablesPermission::SUPPLIER);
        $supplier = $this->recordId === null ? null : Supplier::query()->whereKey($this->recordId)->firstOrFail();
        $terms = trim($this->paymentTermsDays);
        // Every field typed wrong is marked at once (live test M8), with SaveSupplier's own messages.
        $typedWell = $this->checkAll([
            fn () => FieldInput::requiredText($this->name, new FieldError('name', 'payables.supplier.name_required')),
            fn () => FieldInput::phoneWithLandline($this->phone, new FieldError('phone', 'payables.supplier.phone_invalid')),
            fn () => FieldInput::email($this->email, new FieldError('email', 'payables.supplier.email_invalid')),
            fn () => $terms === '' || (ctype_digit($terms) && (int) $terms <= 365) || throw new FieldError('payment_terms_days', 'payables.supplier.terms_invalid'),
        ], self::FIELDS);
        if (! $typedWell) {
            return;
        }

        $saved = $this->handleFieldErrors(fn (): Supplier => app(SaveSupplier::class)->handle($supplier, [
            'name' => $this->name,
            'tax_no' => $this->taxNo,
            'phone' => $this->phone,
            'email' => $this->email,
            'bank_name' => $this->bankName,
            'bank_account_no' => $this->bankAccountNo,
            'bank_account_no_clear' => $this->clearBankAccountNo,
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

    /** @var array<string, string>|null the expense accounts offered, read once per request */
    private ?array $accounts = null;

    /** @return array<string, string> */
    private function accounts(): array
    {
        return $this->accounts ??= app(SupplierAccounts::class)->expenseOptions();
    }

    public function render(): View
    {
        $title = $this->recordId === null ? __('payables.suppliers.add') : __('payables.suppliers.edit', ['name' => $this->name]);

        return view('payables::livewire.suppliers.form', [
            'title' => $title,
            'accounts' => $this->accounts(),
            'backUrl' => route('payables.suppliers', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }
}
