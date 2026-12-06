{{--
    A transfer (Transfers\Form): from and to ($accounts: every money account), the day, the amount, the bank's reference
    and what for; after a refusal for a closed month, "Post on today's date instead".
--}}
<x-ui::form-page :eyebrow="__('banking.eyebrow')" :title="__('banking.transfer.title')" :back-url="$backUrl" :back-label="__('banking.transfers.back')">
    <x-ui::form submit="save" :submit-label="__('banking.transfer.save')">
        <x-ui::field.select name="from" :label="__('banking.transfer.from')" :options="$accounts" required />
        <x-ui::field.select name="to" :label="__('banking.transfer.to')" :options="$accounts" required />
        <x-ui::field.date name="date" :label="__('banking.transfer.date')" required />
        <x-ui::field.money name="amount" :label="__('banking.transfer.amount')" required />
        <x-ui::field.text name="reference" :label="__('banking.transfer.reference')" :hint="__('banking.transfer.reference_hint')" maxlength="255" />
        <x-ui::field.text name="description" :label="__('banking.transfer.description')" :hint="__('banking.transfer.description_hint')" required full />
        <x-ui::field.post-on-today :offer="$offerPostOnToday" :label="__('banking.post_on_today')" :hint="__('banking.post_on_today_hint')" />
    </x-ui::form>
</x-ui::form-page>
