{{--
    A bank adjustment (Adjustments\Form): the bank ($banks), the day, money out or in ($directions), the amount, what
    for, and the account on the other side ($counters; none chosen: Bank charges or Bank interest earned).
--}}
<x-ui::form-page :eyebrow="__('banking.eyebrow')" :title="__('banking.adjustment.title')" :back-url="$backUrl" :back-label="__('banking.adjustments.back')">
    @if ($lineDone !== null)
        {{-- Opened from a statement line matched already (the browser's Back after a save from it): no second save from it (live re-test N9). --}}
        <section class="ui-panel flex flex-col gap-3" role="status">
            <p class="m-0 font-semibold">{{ __('ui.bank_line.done') }}</p>
            <p class="m-0"><a href="{{ $lineDone }}" class="ui-btn">{{ __('ui.bank_line.back') }}</a></p>
        </section>
    @else
    <x-ui::form submit="save" :submit-label="__('banking.adjustment.save')">
        <x-ui::field.select name="bank" :label="__('banking.adjustment.bank')" :options="$banks" :placeholder="false" required />
        <x-ui::field.date name="date" :label="__('banking.adjustment.date')" required />
        <x-ui::field.select name="direction" :label="__('banking.adjustment.direction')" :options="$directions" :placeholder="false" required />
        <x-ui::field.money name="amount" :label="__('banking.adjustment.amount')" required />
        <x-ui::field.text name="description" :label="__('banking.adjustment.description')" :hint="__('banking.adjustment.description_hint')" required full />
        <x-ui::field.select name="counter" :label="__('banking.adjustment.counter')" :hint="__('banking.adjustment.counter_hint')" :options="$counters" :placeholder="__('banking.adjustment.counter_default')" />
        <x-ui::field.post-on-today :offer="$offerPostOnToday" :label="__('banking.post_on_today')" :hint="__('banking.post_on_today_hint')" />
    </x-ui::form>
    @endif
</x-ui::form-page>
