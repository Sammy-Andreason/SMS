@props([
    'columns',
    'rows',
    'page',
    'links' => [],
])
{{--
    A report's rows in the kit's table look (the reports screens of Fees and Payables, and every later one): one column
    per Report column, numbers to the right (ReportValue), a row whose `voided` is true struck through, and a cell
    linked when $links names it for that row (row index => ['column' => key, 'url' => ...]). Keyed by $page, so a new
    page replaces the rows.
--}}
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
