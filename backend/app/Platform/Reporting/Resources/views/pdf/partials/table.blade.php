{{--
    One report table in a PDF: $headers, a list of [label, numeric]; $rows, each a list of [text, numeric] cells in the
    same order; optionally $kinds, each row's `row_kind` by index (a statement's heading, line or total, plan M14), set
    on the row as its class; and optionally $empty, a row of text shown when there are no rows. Numeric cells (amounts,
    counts) are right-aligned. The header row repeats on every page. Used by reporting::pdf.table and the month-end
    pack. dompdf reads this CSS: keep to CSS 2.1.
--}}
<table class="report">
    <thead>
        <tr>
            @foreach ($headers as [$label, $numeric])
                <th @class(['num' => $numeric])>{{ $label }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse ($rows as $i => $cells)
            @if (isset($kinds[$i]))
                <tr class="{{ $kinds[$i] }}">
            @else
                <tr>
            @endif
                @foreach ($cells as [$text, $numeric])
                    <td @class(['num' => $numeric])>{{ $text }}</td>
                @endforeach
            </tr>
        @empty
            @isset($empty)
                <tr><td colspan="{{ count($headers) }}">{{ $empty }}</td></tr>
            @endisset
        @endforelse
    </tbody>
</table>
