{{--
    The journals (Journals\Index): the nightly check's banner when it failed (else when it last passed), the date
    range and the register's year with Export above the kit table, whose own filters are kind, source and account and
    whose search (the kit's) is the journal number.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.journals.title')" :subtitle="__('ledger.journals.subtitle')">
        @if ($export !== null)
            <x-slot:actions>
                <label class="ui-label">
                    {{ __('ledger.register.for_year') }}
                    <select class="ui-input" wire:model.live="year">
                        @foreach ($years as $value)
                            <option value="{{ $value }}">{{ $value }}</option>
                        @endforeach
                    </select>
                </label>
                <x-ui::export-button :export="$export" />
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    @if ($failedOn !== null)
        <p class="ui-note ui-note-bad m-0" role="alert">{{ __('ledger.verify.failed_banner', ['date' => $failedOn]) }}</p>
    @elseif ($passedOn !== null)
        <p class="ui-note m-0" role="status">{{ __('ledger.verify.passed_note', ['date' => $passedOn]) }}</p>
    @endif

    <div class="flex flex-wrap items-end gap-2">
        <label class="ui-label">
            {{ __('ledger.reports.from') }}
            <input type="date" class="ui-input" wire:model.live.debounce.500ms="from">
        </label>
        <label class="ui-label">
            {{ __('ledger.reports.to') }}
            <input type="date" class="ui-input" wire:model.live.debounce.500ms="to">
        </label>
    </div>

    <x-ui::table :table="$table" />
</div>
