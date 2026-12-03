<x-ui::form-page :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.concessions.end')" :back-url="$backUrl" :back-label="__('fees.concessions.back')">
    <p class="m-0">{{ $student }} · {{ $label }} · {{ \App\Modules\Fees\Support\ConcessionLabel::months($concession) }}</p>
    @if ($endable)
        <x-ui::form submit="save" :submit-label="__('fees.concessions.end')">
            <x-ui::field.select name="lastMonth" :label="__('fees.concessions.last_month')" :hint="__('fees.concessions.last_month_hint')" :options="$monthOptions" required />
            <x-ui::field.textarea name="reason" :label="__('fees.concessions.reason')" required />
        </x-ui::form>
    @else
        <p class="m-0 text-muted">{{ __('fees.concessions.not_endable') }}</p>
    @endif
</x-ui::form-page>
