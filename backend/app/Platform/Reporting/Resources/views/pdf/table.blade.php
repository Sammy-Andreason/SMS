{{--
    A report as a PDF table (ReportOutput): $headers, a list of [label, numeric], and $rows, each a list of
    [text, numeric] cells in the same order, and optionally $kinds, each row's `row_kind` by index (a statement's
    heading, line or total, plan M14), set on the row as its class. Numeric cells (amounts, counts) are right-aligned.
    The header row repeats on every page.
--}}
@extends('reporting::pdf.layout')

@section('content')
    <table class="report">
        <thead>
            <tr>
                @foreach ($headers as [$label, $numeric])
                    <th @class(['num' => $numeric])>{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $i => $cells)
                @if (isset($kinds[$i]))
                    <tr class="{{ $kinds[$i] }}">
                @else
                    <tr>
                @endif
                    @foreach ($cells as [$text, $numeric])
                        <td @class(['num' => $numeric])>{{ $text }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
@endsection
