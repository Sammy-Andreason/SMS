{{--
    A petty cash voucher (PettyCash\Voucher): the float it is spent from ($accounts), the day, the payee, what for, the
    account it is charged to ($expenseOptions), the amount (at most $limit) and the receipt's photo; after a refusal for
    a closed month, "Post on today's date instead".
--}}
<x-ui::form-page :eyebrow="__('payables.eyebrow')" :title="__('payables.petty_cash.voucher_title')" :back-url="$backUrl" :back-label="__('payables.petty_cash.back')">
    <x-ui::form submit="save" :submit-label="__('payables.petty_cash.save')">
        <x-ui::field.select name="account" :label="__('payables.petty_cash.float_account')" :options="$accounts" :placeholder="false" required />
        <x-ui::field.date name="spentOn" :label="__('payables.petty_cash.spent_on')" required />
        <x-ui::field.text name="payee" :label="__('payables.petty_cash.payee')" maxlength="255" required />
        <x-ui::field.select name="expenseAccount" :label="__('payables.petty_cash.expense_account')" :options="$expenseOptions" required />
        <x-ui::field.text name="description" :label="__('payables.petty_cash.description')" required full />
        <x-ui::field.money name="amount" :label="__('payables.petty_cash.amount')" :hint="__('payables.petty_cash.amount_hint', ['limit' => $limit])" required />
        <x-ui::field.upload wire:model="receipt" :label="__('payables.petty_cash.receipt')" :hint="__('payables.petty_cash.receipt_hint')" accept="image/*,application/pdf" />
        @if ($offerPostOnToday)
            <x-ui::field.toggle name="postOnToday" :label="__('payables.pay.post_on_today')" :hint="__('payables.pay.post_on_today_hint')" />
        @endif
    </x-ui::form>
</x-ui::form-page>
