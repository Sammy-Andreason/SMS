@props([
    'columns',
    'rows',
    'page',
    'links' => [],
    'actions' => [],
])
{{--
    A report's rows in the kit's table look (the reports screens of Fees and Payables, and every later one): one column
    per Report column, numbers to the right (ReportValue), a row whose `voided` is true struck through, and a cell
    linked when $links names it for that row (row index => ['column' => key, 'url' => ...]), a statement's heading and
    total rows (`row_kind`, plan M14) set apart, and buttons in a last column
    when $actions names any for a row (row index => list of ['label' => translated text, 'method' => the component's
    method, 'argument' => what it is called with, 'danger' => bool]: a list's Void, VoidsFromDialog::askVoidOf). Keyed
    by $page, so a new page replaces the rows.
--}}
<div class="overflow-x-auto">
    <table class="ui-table">
        <thead>
            <tr>
                @foreach ($columns as $column)
                    <th scope="col">{{ __($column->labelKey) }}</th>
                @endforeach
                @if ($actions !== [])
                    <th scope="col"><span class="sr-only">{{ __('ui.table.actions') }}</span></th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $i => $row)
                <tr wire:key="report-row-{{ $page }}-{{ $i }}" @class(['line-through text-muted' => ($row['voided'] ?? false) === true, 'ui-row-heading' => ($row['row_kind'] ?? null) === 'heading', 'ui-row-total' => ($row['row_kind'] ?? null) === 'total'])>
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
                    @if ($actions !== [])
                        <td class="text-right">
                            @foreach ($actions[$i] ?? [] as $action)
                                <button type="button" @class(['ui-btn ui-btn-sm', 'ui-btn-danger' => $action['danger'] ?? false]) wire:click="{{ $action['method'] }}(@js($action['argument']))">{{ $action['label'] }}</button>
                            @endforeach
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
