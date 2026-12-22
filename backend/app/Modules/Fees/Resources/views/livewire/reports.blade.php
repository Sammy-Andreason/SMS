{{--
    The fee reports (Livewire\Reports): with none chosen, the list; with one, its params, its rows a page at a time in
    the kit's table look (the Report's own columns), and Export. Read only.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.reports.eyebrow')" :title="__($chosen?->title() ?? 'fees.reports.title')" :subtitle="$period ?? __('fees.reports.intro')">
        @if ($export !== null)
            <x-slot:actions>
                <x-ui::export-button :export="$export" />
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <nav class="flex flex-wrap gap-2" aria-label="{{ __('fees.reports.title') }}">
        @foreach ($reports as $key => $title)
            <a href="{{ route('fees.reports', ['school' => $school, 'report' => $key]) }}" @class(['ui-btn ui-btn-sm', 'ui-btn-primary' => $chosen?->key() === $key])>{{ __($title) }}</a>
        @endforeach
    </nav>

    @if ($chosen === null)
        <x-ui::empty-state :title="__('fees.reports.choose')" />
    @else
        @if ($params !== [])
            <div class="flex flex-wrap items-end gap-2">
                @if (in_array('day', $params, true))
                    <label class="ui-label">{{ __('fees.reports.param.day') }}
                        <input type="date" class="ui-input" wire:model.live="day">
                    </label>
                @endif
                @if (in_array('from', $params, true))
                    <label class="ui-label">{{ __('fees.reports.param.from') }}
                        <input type="date" class="ui-input" wire:model.live="from">
                    </label>
                    <label class="ui-label">{{ __('fees.reports.param.to') }}
                        <input type="date" class="ui-input" wire:model.live="to">
                    </label>
                @endif
                @if (in_array('by', $params, true))
                    <label class="ui-label">{{ __('fees.reports.param.by') }}
                        <select class="ui-input" wire:model.live="by">
                            @foreach ($groupings as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if (in_array('show', $params, true) && count($shows) > 1)
                    {{-- "Students with no deposit yet" only while the school has a standard amount (pilot plan B2.6). --}}
                    <label class="ui-label">{{ __('fees.reports.deposits_held.show') }}
                        <select class="ui-input" wire:model.live="show">
                            @foreach ($shows as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if (in_array('flagged', $params, true))
                    {{-- Plan discounts given: all, or only those whose payment was entered after the last day (R48). --}}
                    <label class="ui-label">{{ __('fees.reports.plan_discounts_given.flagged') }}
                        <select class="ui-input" wire:model.live="flagged">
                            @foreach ($flags as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if (in_array('year', $params, true))
                    <label class="ui-label">{{ __('fees.reports.param.year') }}
                        <select class="ui-input" wire:model.live="year">
                            @foreach ($years as $value)
                                <option value="{{ $value }}">{{ $value }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>
        @endif

        @if ($tooLong)
            <p class="ui-note m-0" role="status">{{ __('fees.reports.too_long') }}</p>
        @elseif ($rows === [])
            <x-ui::empty-state :title="__('fees.reports.empty')" />
        @else
            <x-ui::report-table :columns="$columns" :rows="$rows" :page="$page" />
        @endif

        <x-ui::report-pager :page="$page" :more="$more" />
    @endif
</div>
