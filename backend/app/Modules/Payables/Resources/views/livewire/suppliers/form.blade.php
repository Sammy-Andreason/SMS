{{-- A supplier's details ($title, $accounts the postable expense accounts, $backUrl). --}}
<x-ui::form-page :eyebrow="__('payables.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('payables.suppliers.back')">
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('payables.suppliers.add') : __('ui.form.save')">
        <x-ui::field.text name="name" :label="__('payables.suppliers.name')" required />
        <x-ui::field.text name="taxNo" :label="__('payables.suppliers.tax_no')" :hint="__('payables.suppliers.tax_no_hint')" maxlength="50" />
        <x-ui::field.phone name="phone" :label="__('payables.suppliers.phone')" />
        <x-ui::field.email name="email" :label="__('payables.suppliers.email')" />
        <x-ui::field.text name="bankName" :label="__('payables.suppliers.bank_name')" maxlength="100" />
        <x-ui::field.text name="bankAccountNo" :label="__('payables.suppliers.bank_account_no')" :hint="$accountNoLast4 === null ? __('payables.suppliers.bank_account_no_hint') : __('payables.suppliers.bank_account_no_held', ['ending' => __('payables.suppliers.ending', ['last4' => $accountNoLast4])])" maxlength="50" autocomplete="off" />
        @if ($accountNoLast4 !== null)
            <x-ui::field.toggle name="clearBankAccountNo" :label="__('payables.suppliers.clear_bank_account_no')" />
        @endif
        <x-ui::field.select name="defaultExpenseAccount" :label="__('payables.suppliers.default_expense_account')" :hint="__('payables.suppliers.default_expense_account_hint')" :options="$accounts" :placeholder="__('payables.suppliers.no_default')" />
        <x-ui::field.text name="paymentTermsDays" :label="__('payables.suppliers.terms')" :hint="__('payables.suppliers.terms_hint')" inputmode="numeric" maxlength="3" required />
    </x-ui::form>
</x-ui::form-page>
