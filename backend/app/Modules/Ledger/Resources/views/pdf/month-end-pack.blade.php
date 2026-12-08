{{--
    The month-end pack (Documents\MonthEndPack), A4, in the PDF frame (reporting::pdf.layout): a contents page naming
    each report with its period, or why it is left out; then each report on its own page, as its own PDF table would
    print it (headers, cells, the statement row kinds). dompdf reads this CSS: keep to CSS 2.1, no flex or grid.
--}}
@extends('reporting::pdf.layout')

@section('content')
    <h2 style="font-size: 11pt;">{{ __('ledger.pack.contents') }}</h2>
    <table class="report">
        <thead>
            <tr>
                <th>{{ __('ledger.pack.report') }}</th>
                <th>{{ __('ledger.pack.covers') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($sections as $section)
                <tr>
                    <td>{{ $section['title'] }}</td>
                    <td>{{ $section['left_out'] ?? $section['period'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @foreach ($sections as $section)
        @if ($section['table'] !== null)
            <div style="page-break-before: always;">
                <h2 style="font-size: 11pt; margin-bottom: 0;">{{ $section['title'] }}</h2>
                <p class="meta" style="margin-top: 2px;">{{ $section['period'] }}</p>
                <table class="report">
                    <thead>
                        <tr>
                            @foreach ($section['table']['headers'] as [$label, $numeric])
                                <th @class(['num' => $numeric])>{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($section['table']['rows'] as $i => $cells)
                            @if (isset($section['table']['kinds'][$i]))
                                <tr class="{{ $section['table']['kinds'][$i] }}">
                            @else
                                <tr>
                            @endif
                                @foreach ($cells as [$text, $numeric])
                                    <td @class(['num' => $numeric])>{{ $text }}</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($section['table']['headers']) }}">{{ __('ledger.pack.nothing') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
    @endforeach
@endsection
