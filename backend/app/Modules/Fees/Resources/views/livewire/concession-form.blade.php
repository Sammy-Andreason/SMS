<x-ui::form-page :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.concessions.propose')" :back-url="$backUrl" :back-label="__('fees.concessions.back')">
    <x-ui::form submit="save" :submit-label="__('fees.concessions.propose_submit')">
        <x-ui::field.select name="enrolment" :label="__('fees.concessions.student')" :options="$enrolmentOptions" live required />
        <x-ui::field.select name="type" :label="__('fees.concessions.type')" :options="$typeOptions" required />
        <x-ui::field.select name="head" :label="__('fees.concessions.head')" :hint="__('fees.concessions.head_hint')" :options="$headOptions" required />
        <x-ui::field.select name="method" :label="__('fees.concessions.method')" :options="$methodOptions" :placeholder="false" live required />
        @if ($method === 'percent')
            <x-ui::field.text name="percent" :label="__('fees.concessions.percent_label')" :hint="__('fees.concessions.percent_hint')" inputmode="decimal" required />
        @else
            <x-ui::field.money name="amount" :label="__('fees.concessions.amount_label')" :hint="__('fees.concessions.amount_hint')" required />
        @endif
        <x-ui::field.select name="fromMonth" :label="__('fees.concessions.from_month')" :options="$months" live required />
        @if ($instalmentNote !== null)
            <p class="m-0 text-muted text-[12.5px]" role="note">{{ $instalmentNote }}</p>
        @endif
        <x-ui::field.select name="toMonth" :label="__('fees.concessions.to_month')" :hint="__('fees.concessions.to_month_hint')" :options="$months" :placeholder="__('fees.concessions.no_end')" />
        <x-ui::field.textarea name="reason" :label="__('fees.concessions.reason')" required />
    </x-ui::form>
</x-ui::form-page>
