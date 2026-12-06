{{-- A bank account's details (Accounts\Form): the bank's name, the branch, the account number (never shown; its ending in the hint) and a tick that removes it; and a link to its statement format ($formatUrl, Accounts\Format). --}}
<x-ui::form-page :eyebrow="__('banking.eyebrow')" :title="__('banking.accounts.edit', ['name' => $ledgerName])" :back-url="$backUrl" :back-label="__('banking.accounts.back')">
    <p class="m-0 mb-4 flex flex-wrap items-center gap-3">
        <span class="text-muted">{{ $formatSaved ? __('banking.format.saved_hint') : __('banking.format.missing_hint') }}</span>
        <a href="{{ $formatUrl }}" class="ui-btn">{{ __('banking.format.open') }}</a>
    </p>
    <x-ui::form submit="save" :submit-label="__('ui.form.save')">
        <x-ui::field.text name="bankName" :label="__('banking.accounts.bank_name')" maxlength="100" required />
        <x-ui::field.text name="branch" :label="__('banking.accounts.branch')" maxlength="100" />
        <x-ui::field.text name="accountNo" :label="__('banking.accounts.account_no')" :hint="$accountNoLast4 === null ? __('banking.accounts.account_no_hint') : __('banking.accounts.account_no_held', ['ending' => __('banking.accounts.ending', ['last4' => $accountNoLast4])])" maxlength="50" autocomplete="off" />
        @if ($accountNoLast4 !== null)
            <x-ui::field.toggle name="clearAccountNo" :label="__('banking.accounts.clear_account_no')" />
        @endif
    </x-ui::form>
</x-ui::form-page>
