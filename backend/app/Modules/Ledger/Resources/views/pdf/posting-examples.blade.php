{{--
    The worked examples of a module's posting recipes (Documents\PostingExampleSheet), A4, in the PDF frame
    (reporting::pdf.layout): each recipe's journal at the school's own accounts, then the accountant's sign-off. As
    Fees' own sheet. dompdf reads this CSS: keep to CSS 2.1, no flex or grid.
--}}
@extends('reporting::pdf.layout')

@section('content')
    <p>{{ $intro }}</p>

    @foreach ($examples as $example)
        <div style="page-break-inside: avoid; margin-bottom: 10px;">
            <p style="margin-bottom: 2px;"><strong>{{ $example['code'] }}. {{ $example['title'] }}</strong>
                @if ($example['opening']) &middot; {{ __('ledger.posting_examples.opening_journal') }} @endif
            </p>
            <p style="margin: 0 0 4px 0;">{{ $example['explanation'] }}</p>
            <p style="margin: 0 0 4px 0;">{{ __('ledger.posting_examples.dated', ['date' => $example['on'], 'description' => $example['description']]) }}</p>
            <table class="report">
                <thead>
                    <tr>
                        <th>{{ __('ledger.posting_examples.account') }}</th>
                        <th>{{ __('ledger.posting_examples.party') }}</th>
                        <th class="num">{{ __('ledger.posting_examples.debit') }}</th>
                        <th class="num">{{ __('ledger.posting_examples.credit') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($example['lines'] as $line)
                        <tr>
                            <td>{{ $line['account'] }}</td>
                            <td>{{ $line['party'] }}</td>
                            <td class="num">{{ $line['debit'] }}</td>
                            <td class="num">{{ $line['credit'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p style="margin: 2px 0 0 0; color: #6b7280;">{{ __('ledger.posting_examples.source', ['source' => $example['source']]) }}</p>
        </div>
    @endforeach

    <div style="page-break-inside: avoid; margin-top: 16px;">
        <p><strong>{{ __('ledger.posting_examples.sign_off') }}</strong></p>
        <p>{{ $signOff }}</p>
        <p>{{ __('ledger.posting_examples.signed') }} ______________________________ &nbsp; {{ __('ledger.posting_examples.date') }} ______________</p>
    </div>
@endsection
