{{--
    The payables reports (Livewire\Reports): with none chosen, the list; with one, its params, its rows a page at a time
    in the kit's table look (the Report's own columns; a bill's or a voucher's number links to its page, a voided voucher
    struck through), and Export. Read only.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('payables.eyebrow')" :title="__($chosen?->title() ?? 'payables.reports.title')" :subtitle="$period ?? __('payables.reports.intro')">
        @if ($export !== null)
            <x-slot:actions>
                <x-ui::export-button :export="$export" />
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <nav class="flex flex-wrap gap-2" aria-label="{{ __('payables.reports.title') }}">
        @foreach ($reports as $key => $title)
            <a href="{{ route('payables.reports', ['school' => $school, 'report' => $key]) }}" @class(['ui-btn ui-btn-sm', 'ui-btn-primary' => $chosen?->key() === $key])>{{ __($title) }}</a>
        @endforeach
    </nav>

    @if ($chosen === null)
        <x-ui::empty-state :title="__('payables.reports.choose')" />
    @else
        @if ($params !== [])
            <div class="flex flex-wrap items-end gap-2">
                @if (in_array('account', $params, true) && count($floats) > 1)
                    <label class="ui-label">{{ __('payables.reports.param.account') }}
                        <select class="ui-input" wire:model.live="account">
                            @foreach ($floats as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if (in_array('from', $params, true))
                    <label class="ui-label">{{ __('payables.reports.param.from') }}
                        <input type="date" class="ui-input" wire:model.live="from">
                    </label>
                    <label class="ui-label">{{ __('payables.reports.param.to') }}
                        <input type="date" class="ui-input" wire:model.live="to">
                    </label>
                @endif
            </div>
        @endif

        @if ($rows === [])
            <x-ui::empty-state :title="__('payables.reports.empty')" />
        @else
            <x-ui::report-table :columns="$columns" :rows="$rows" :page="$page" :links="$links" />
        @endif

        <x-ui::report-pager :page="$page" :more="$more" />
    @endif
</div>
