{{--
    A report as a PDF table (ReportOutput): $headers, a list of [label, numeric], and $rows, each a list of
    [text, numeric] cells in the same order. Numeric cells (amounts, counts) are right-aligned. The header row
    repeats on every page.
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
            @foreach ($rows as $cells)
                <tr>
                    @foreach ($cells as [$text, $numeric])
                        <td @class(['num' => $numeric])>{{ $text }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
@endsection
