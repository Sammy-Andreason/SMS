{{--
    A cash count (PettyCash\Count): the account counted ($accounts: the petty cash floats, then cash on hand), the day,
    what was counted and a note; the ledger's balance as of that day ($ledger) beside it.
--}}
<x-ui::form-page :eyebrow="__('payables.eyebrow')" :title="__('payables.cash_count.title')" :back-url="$backUrl" :back-label="__('payables.petty_cash.back')">
    <x-ui::form submit="save" :submit-label="__('payables.cash_count.save')">
        <x-ui::field.select name="account" :label="__('payables.cash_count.account')" :options="$accounts" :placeholder="false" live required />
        <x-ui::field.date name="countedOn" :label="__('payables.cash_count.counted_on')" :hint="__('payables.cash_count.counted_on_hint')" modifier=".live.blur" required />
        @if ($ledger !== null)
            <p class="m-0 md:col-span-2" aria-live="polite">{{ __('payables.cash_count.ledger', ['amount' => $ledger]) }}</p>
        @endif
        <x-ui::field.money name="counted" :label="__('payables.cash_count.counted')" required />
        <x-ui::field.textarea name="note" :label="__('payables.cash_count.note')" :hint="__('payables.cash_count.note_hint')" full />
    </x-ui::form>
</x-ui::form-page>
