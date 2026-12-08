{{--
    The Ledger's financial statements (Livewire\Reports): with none chosen, the list; with one, its params (a range and
    a comparison, a day, or a financial year and month), its rows whole in the kit's table look (headings and totals styled by row_kind), and Export.
    Read only.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__($chosen?->title() ?? 'ledger.reports.title')" :subtitle="$period ?? __('ledger.reports.intro')">
        @if ($export !== null)
            <x-slot:actions>
                <x-ui::export-button :export="$export" />
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <nav class="flex flex-wrap gap-2" aria-label="{{ __('ledger.reports.title') }}">
        @foreach ($reports as $key => $title)
            <a href="{{ route('ledger.reports', ['school' => $school, 'report' => $key]) }}" @class(['ui-btn ui-btn-sm', 'ui-btn-primary' => $chosen?->key() === $key])>{{ __($title) }}</a>
        @endforeach
    </nav>

    @if ($chosen === null)
        <x-ui::empty-state :title="__('ledger.reports.choose')" />
        @if ($mayPack)
            <livewire:ledger::month-end-pack-panel />
        @endif
    @else
        <div class="flex flex-wrap items-end gap-2">
            @if (in_array('from', $params, true))
                <label class="ui-label">{{ __('ledger.reports.from') }}
                    <input type="date" class="ui-input" wire:model.live.debounce.500ms="from">
                </label>
                <label class="ui-label">{{ __('ledger.reports.to') }}
                    <input type="date" class="ui-input" wire:model.live.debounce.500ms="to">
                </label>
            @endif
            @if (in_array('compare', $params, true))
                <label class="ui-label">{{ __('ledger.reports.param.compare') }}
                    <select class="ui-input" wire:model.live="compare">
                        @foreach ($compares as $option => $label)
                            <option value="{{ $option }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            @if (in_array('year', $params, true))
                <label class="ui-label">{{ __('ledger.reports.param.year') }}
                    <select class="ui-input" wire:model.live="year">
                        @foreach ($years as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-label">{{ __('ledger.reports.param.month') }}
                    <select class="ui-input" wire:model.live="month">
                        @foreach ($months as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            @if (in_array('as_of', $params, true))
                <label class="ui-label">{{ __('ledger.reports.param.as_of') }}
                    <input type="date" class="ui-input" wire:model.live.debounce.500ms="as_of">
                </label>
            @endif
        </div>

        <x-ui::report-table :columns="$columns" :rows="$rows" :page="1" />
    @endif
</div>
