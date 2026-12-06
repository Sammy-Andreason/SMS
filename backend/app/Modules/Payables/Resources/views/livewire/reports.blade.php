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
                            <tr wire:key="report-row-{{ $page }}-{{ $i }}" @class(['line-through text-muted' => ($row['voided'] ?? false) === true])>
                                @foreach ($columns as $column)
                                    @php($value = $row[$column->key] ?? null)
                                    <td @class(['text-right tabular-nums' => \App\Platform\Reporting\ReportValue::isNumber($value)])>
                                        @if (($links[$i]['column'] ?? null) === $column->key)
                                            <a href="{{ $links[$i]['url'] }}">{{ \App\Platform\Reporting\ReportValue::text($value) }}</a>
                                        @else
                                            {{ \App\Platform\Reporting\ReportValue::text($value) }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($page > 1 || $more)
            <nav class="flex items-center gap-2" aria-label="{{ __('payables.reports.pages') }}">
                @if ($page > 1)
                    <button type="button" class="ui-btn" wire:click="previousPage">{{ __('payables.reports.previous') }}</button>
                @endif
                <span class="text-muted">{{ __('payables.reports.page', ['page' => $page]) }}</span>
                @if ($more)
                    <button type="button" class="ui-btn" wire:click="nextPage">{{ __('payables.reports.next') }}</button>
                @endif
            </nav>
        @endif
    @endif
</div>
