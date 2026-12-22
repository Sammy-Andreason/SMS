{{--
    A payment's receipt (D29; Documents\ReceiptPdf), A5, in the PDF frame (reporting::pdf.layout, which shows the
    school's name, logo and address and the title). dompdf reads this CSS: keep to CSS 2.1, no flex or grid. A voided
    payment's copy (Documents\VoidReceiptPdf) gives `void`, the line saying when, by whom and why: VOID is printed
    across the page and the line under the number.
--}}
@extends('reporting::pdf.layout')

@section('content')
    @if (($void ?? null) !== null)
        <div style="position: fixed; top: 38%; left: 0; right: 0; text-align: center; font-size: 96pt; font-weight: bold; color: #dc2626; opacity: 0.25; transform: rotate(-30deg);">{{ __('fees.receipt.void_mark') }}</div>
    @endif
    <table class="report" style="margin-bottom: 8px;">
        <tr>
            <td><strong>{{ __('fees.receipt.number') }}</strong> {{ $receiptNo }}</td>
            <td class="num"><strong>{{ __('fees.receipt.date') }}</strong> {{ $date }}</td>
        </tr>
    </table>
    @if (($void ?? null) !== null)
        <p style="color: #b91c1c; font-weight: bold;">{{ __('fees.receipt.void_mark') }} &middot; {{ $void }}</p>
    @endif
    @if ($enteredOn !== null)
        <p class="meta">{{ __('fees.receipt.entered_on', ['date' => $enteredOn]) }}</p>
    @endif

    @foreach ($students as $student)
        <table class="report" style="margin-bottom: 8px;">
            <thead>
                <tr>
                    <th>{{ $student['name'] }} &middot; {{ __('fees.receipt.admission_no') }} {{ $student['admissionNo'] }}@if ($student['class'] !== '') &middot; {{ __('fees.receipt.class') }} {{ $student['class'] }}@endif</th>
                    <th class="num">{{ __('fees.receipt.amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($student['paidFor'] as $row)
                    <tr><td>{{ $row['charge'] }}</td><td class="num">{{ $row['amount'] }}</td></tr>
                @endforeach
                @if ($student['hasAdvance'])
                    <tr><td>{{ __('fees.receipt.advance') }}</td><td class="num">{{ $student['advance'] }}</td></tr>
                @endif
                <tr><td><strong>{{ __('fees.receipt.still_owed') }}</strong></td><td class="num"><strong>{{ $student['stillOwed'] }}</strong></td></tr>
                @if (($student['offer'] ?? null) !== null)
                    <tr><td colspan="2">{{ $student['offer'] }}</td></tr>
                @endif
            </tbody>
        </table>
    @endforeach

    <table class="report">
        <tr><td><strong>{{ __('fees.receipt.total') }}</strong></td><td class="num"><strong>{{ $total }}</strong></td></tr>
        <tr><td colspan="2">{{ __('fees.receipt.in_words') }}: {{ $inWords }}</td></tr>
        <tr><td colspan="2">{{ __('fees.receipt.method') }}: {{ $method }}@if ($reference !== null) &middot; {{ __('fees.receipt.reference') }}: {{ $reference }}@endif</td></tr>
        @if ($payer !== null)
            <tr><td colspan="2">{{ __('fees.receipt.payer') }}: {{ $payer }}</td></tr>
        @endif
        <tr><td colspan="2">{{ __('fees.receipt.received_by') }}: {{ $receivedBy }}</td></tr>
    </table>
@endsection
