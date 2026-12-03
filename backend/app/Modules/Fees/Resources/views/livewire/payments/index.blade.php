{{--
    The payments list (Payments\Index): the search (receipt number, journal number, student) and the bank date range
    above the kit table, whose own filters are method, account and clerk. A voided payment's row is struck through.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.payments.eyebrow')" :title="__('fees.payments.title')" :subtitle="__('fees.payments.intro')">
        @if ($recordUrl !== null)
            <x-slot:actions>
                <a href="{{ $recordUrl }}" class="ui-btn ui-btn-primary">{{ __('fees.payments.record_link') }}</a>
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <x-ui::flash />

    <div class="flex flex-wrap items-end gap-2">
        <label class="ui-label min-w-[220px] flex-1">
            {{ __('ui.table.search') }}
            <input type="search" class="ui-input" wire:model.live.debounce.300ms="search" placeholder="{{ __('ui.table.search_placeholder') }}">
        </label>
        <label class="ui-label">
            {{ __('fees.payments.from') }}
            <input type="date" class="ui-input" wire:model.live="from">
        </label>
        <label class="ui-label">
            {{ __('fees.payments.to') }}
            <input type="date" class="ui-input" wire:model.live="to">
        </label>
    </div>

    <x-ui::table :table="$table" />
</div>
