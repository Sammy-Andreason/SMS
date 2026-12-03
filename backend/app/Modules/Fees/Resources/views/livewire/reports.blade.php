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
            <div class="overflow-x-auto">
                <table class="ui-table">
                    <thead>
                        <tr>
                            @foreach ($columns as $column)
                                <th scope="col">{{ __($column->labelKey) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $i => $row)
                            <tr wire:key="report-row-{{ $page }}-{{ $i }}">
                                @foreach ($columns as $column)
                                    @php($value = $row[$column->key] ?? null)
                                    <td @class(['text-right tabular-nums' => \App\Platform\Reporting\ReportValue::isNumber($value)])>{{ \App\Platform\Reporting\ReportValue::text($value) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($page > 1 || $more)
            <nav class="flex items-center gap-2" aria-label="{{ __('fees.reports.pages') }}">
                @if ($page > 1)
                    <button type="button" class="ui-btn" wire:click="previousPage">{{ __('fees.reports.previous') }}</button>
                @endif
                <span class="text-muted">{{ __('fees.reports.page', ['page' => $page]) }}</span>
                @if ($more)
                    <button type="button" class="ui-btn" wire:click="nextPage">{{ __('fees.reports.next') }}</button>
                @endif
            </nav>
        @endif
    @endif
</div>
