{{--
    A student's fee statement (Documents\StatementPdf), A4, in the PDF frame (reporting::pdf.layout). The rows with
    their running balance (what is owed less what is held in advance: below nothing, in credit), then the tie-out to
    the books. dompdf reads this CSS: keep to CSS 2.1, no flex or grid.
--}}
@extends('reporting::pdf.layout')

@section('content')
    <p><strong>{{ $student }}</strong> &middot; {{ __('fees.receipt.admission_no') }} {{ $admissionNo }}</p>

    <table class="report" style="margin-bottom: 8px;">
        <thead>
            <tr>
                <th>{{ __('fees.statement.date') }}</th>
                <th>{{ __('fees.statement.description') }}</th>
                <th class="num">{{ __('fees.statement.debit') }}</th>
                <th class="num">{{ __('fees.statement.credit') }}</th>
                <th class="num">{{ __('fees.statement.balance') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr><td></td><td>{{ __('fees.statement.opening') }}</td><td></td><td></td><td class="num">{{ $opening }}</td></tr>
            @foreach ($rows as $row)
                <tr @if ($row['memo']) style="color: #6b7280;" @endif>
                    <td>{{ $row['on'] }}</td>
                    <td>{{ $row['description'] }}</td>
                    <td class="num">{{ $row['debit'] }}</td>
                    <td class="num">{{ $row['credit'] }}</td>
                    <td class="num">{{ $row['balance'] }}</td>
                </tr>
            @endforeach
            <tr><td></td><td><strong>{{ __('fees.statement.closing') }}</strong></td><td></td><td></td><td class="num"><strong>{{ $closing }}</strong></td></tr>
        </tbody>
    </table>

    <table class="report">
        <thead><tr><th>{{ __('fees.statement.tie_out') }}</th><th class="num">{{ __('fees.statement.amount') }}</th></tr></thead>
        <tbody>
            <tr><td>{{ __('fees.statement.closing') }}</td><td class="num">{{ $closing }}</td></tr>
            <tr><td>{{ __('fees.statement.receivable') }}</td><td class="num">{{ $receivable }}</td></tr>
            <tr><td>{{ __('fees.statement.advance') }}</td><td class="num">{{ $advance }}</td></tr>
            @if ($usable !== null)
                <tr><td>{{ __('fees.statement.usable') }}</td><td class="num">{{ $usable }}</td></tr>
            @endif
            <tr><td>{{ __('fees.statement.ledger') }}</td><td class="num">{{ $ledger }}</td></tr>
            <tr><td><strong>{{ __('fees.statement.difference') }}</strong></td><td class="num" @if (! $ties) style="color: #b91c1c;" @endif><strong>{{ $difference }}</strong></td></tr>
        </tbody>
    </table>
    @if ($deposit !== null)
        {{-- Outside the balance: the deposit is never fees owed or advance (R26, pilot plan B2.6). --}}
        <p>{{ $deposit }}</p>
    @endif
    {{-- While a plan discount can still be earned (pilot plan F2.4, ruling C-10): each offer, then what to pay by when. --}}
    @foreach ($offers as $offer)
        <p>{{ $offer }}</p>
    @endforeach
    @foreach ($hints as $hint)
        <p><strong>{{ $hint }}</strong></p>
    @endforeach
@endsection
