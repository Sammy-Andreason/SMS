<x-fees::setup.form-page tab="heads" :title="$title" :back-url="$backUrl">
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('fees.heads.add') : __('ui.form.save')">
        <x-ui::field.text name="code" :label="__('fees.heads.code')" :hint="__('fees.heads.code_hint')" maxlength="10" required />
        <x-ui::field.text name="name" :label="__('fees.heads.name')" required />
        <x-ui::field.select name="basis" :label="__('fees.heads.basis')" :hint="$system ? __('fees.heads.system_hint') : __('fees.heads.basis_hint')" :options="$basisOptions" :disabled="$system" required />
        <x-ui::field.select name="appliesTo" :label="__('fees.heads.applies_to')" :hint="__('fees.heads.applies_to_hint')" :options="$appliesToOptions" :disabled="$system" required />
        <x-ui::field.select name="incomeAccount" :label="__('fees.heads.income_account')" :options="$incomeAccounts" required />
        <x-ui::field.select name="concessionAccount" :label="__('fees.heads.concession_account')" :hint="__('fees.heads.concession_account_hint')" :options="$incomeAccounts" required />
    </x-ui::form>
</x-fees::setup.form-page>
