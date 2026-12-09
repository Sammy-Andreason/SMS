{{--
    A payment voucher (D28; Documents\VoucherPdf), A5, in the PDF frame (reporting::pdf.layout, which shows the school's
    name, logo and address and the title). dompdf reads this CSS: keep to CSS 2.1, no flex or grid. The supplier's bank
    account is shown by its last four characters only. A voided payment gives `void`, the line saying when, by whom and
    why: VOID is printed across the page and the line under the number.
--}}
@extends('reporting::pdf.layout')

@section('content')
    @if (($void ?? null) !== null)
        <div style="position: fixed; top: 38%; left: 0; right: 0; text-align: center; font-size: 96pt; font-weight: bold; color: #dc2626; opacity: 0.25; transform: rotate(-30deg);">{{ __('payables.voucher.void_mark') }}</div>
    @endif
    <table class="report" style="margin-bottom: 8px;">
        <tr>
            <td><strong>{{ __('payables.voucher.number') }}</strong> {{ $voucherNo }}</td>
            <td class="num"><strong>{{ __('payables.voucher.date') }}</strong> {{ $date }}</td>
        </tr>
    </table>
    @if (($void ?? null) !== null)
        <p style="color: #b91c1c; font-weight: bold;">{{ __('payables.voucher.void_mark') }} &middot; {{ $void }}</p>
    @endif
    @if ($enteredOn !== null)
        <p class="meta">{{ __('payables.voucher.entered_on', ['date' => $enteredOn]) }}</p>
    @endif

    <p style="margin: 0 0 8px 0;">
        <strong>{{ __('payables.voucher.paid_to') }}</strong> {{ $supplier }}
        @if ($taxNo !== null && $taxNo !== '') &middot; {{ __('payables.voucher.tax_no') }} {{ $taxNo }}@endif
        @if ($bank !== null)<br>{{ __('payables.voucher.bank') }} {{ $bank }}@endif
    </p>

    <table class="report" style="margin-bottom: 8px;">
        <thead>
            <tr>
                <th>{{ __('payables.voucher.bill') }}</th>
                <th>{{ __('payables.voucher.bill_date') }}</th>
                <th>{{ __('payables.voucher.for') }}</th>
                <th class="num">{{ __('payables.voucher.amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($bills as $row)
                <tr><td>{{ $row['number'] }}</td><td>{{ $row['date'] }}</td><td>{{ $row['description'] }}</td><td class="num">{{ $row['amount'] }}</td></tr>
            @endforeach
        </tbody>
    </table>

    <table class="report">
        <tr><td>{{ __('payables.voucher.settled') }}</td><td class="num">{{ $settled }}</td></tr>
        @if ($withheld !== null)
            <tr><td>{{ __('payables.voucher.withheld') }}</td><td class="num">{{ $withheld }}</td></tr>
        @endif
        <tr><td><strong>{{ __('payables.voucher.total') }}</strong></td><td class="num"><strong>{{ $total }}</strong></td></tr>
        <tr><td colspan="2">{{ __('payables.voucher.in_words') }}: {{ $inWords }}</td></tr>
        <tr><td colspan="2">{{ __('payables.voucher.method') }}: {{ $method }}@if ($reference !== null) &middot; {{ __('payables.voucher.reference') }}: {{ $reference }}@endif</td></tr>
        <tr><td colspan="2">{{ __('payables.voucher.recorded_by') }}: {{ $recordedBy }}</td></tr>
    </table>

    {{-- Lines to sign, as a paper voucher has (live test M6). --}}
    <table style="width: 100%; margin-top: 36px; border-collapse: collapse;">
        <tr>
            @foreach ([__('payables.voucher.prepared_by'), __('payables.voucher.approved_by'), __('payables.voucher.received_by')] as $role)
                <td style="width: 33%; padding: 0 8px; vertical-align: bottom;">
                    <div style="height: 40px; border-bottom: 1px solid #000;"></div>
                    <div style="padding-top: 4px;">{{ $role }}</div>
                    <div class="meta">{{ __('payables.voucher.sign_name_date') }}</div>
                </td>
            @endforeach
        </tr>
    </table>
@endsection
