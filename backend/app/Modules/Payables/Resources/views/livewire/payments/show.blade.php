{{--
    One payment (Payments\Show), as its voucher shows it ($voucher: VoucherPdf's contents; each bill opens the bill's
    page), the account it left ($account), its journal ($journal, linked by $journalUrl for whoever may open it), a
    voided one's note ($voucher['void']); Open voucher ($canOpen; opened once at once after Save and print, $printNow); Void with
    its confirm dialog and reason ($canVoid, $voidConfirm).
--}}
<x-ui::form-page :eyebrow="__('payables.eyebrow')" :title="__('payables.payments.page_title', ['voucher' => $voucher['voucherNo']])" :back-url="$backUrl" :back-label="$backLabel">
    <div class="flex flex-col gap-4" @if ($printNow) x-init="$wire.openVoucher()" @endif>
        <x-ui::flash />

        @if ($voucher['void'] !== null)
            <p class="ui-note m-0" role="status">{{ $voucher['void'] }}</p>
        @else
            <p class="ui-note ui-note-good m-0" role="status">
                @if ($journal !== null && $journalUrl !== null)
                    <a href="{{ $journalUrl }}" class="underline">{{ __('payables.payments.posted', ['journal' => $journal['journal_no']]) }}</a>
                @else
                    {{ __('payables.payments.posted', ['journal' => $journal['journal_no'] ?? '']) }}
                @endif
            </p>
        @endif

        <dl class="m-0 grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
            <div><dt class="text-muted">{{ __('payables.voucher.paid_to') }}</dt><dd class="m-0">{{ $voucher['supplier'] }}</dd></div>
            @if ($voucher['bank'] !== null)
                <div><dt class="text-muted">{{ __('payables.voucher.bank') }}</dt><dd class="m-0">{{ $voucher['bank'] }}</dd></div>
            @endif
            <div><dt class="text-muted">{{ __('payables.payment.paid_on') }}</dt><dd class="m-0">{{ $voucher['date'] }}</dd></div>
            @if ($voucher['enteredOn'] !== null)
                <div><dt class="text-muted">{{ __('payables.payment.entry_date') }}</dt><dd class="m-0">{{ $voucher['enteredOn'] }}</dd></div>
            @endif
            <div><dt class="text-muted">{{ __('payables.payment.method') }}</dt><dd class="m-0">{{ $voucher['method'] }}@if ($voucher['reference'] !== null) &middot; {{ $voucher['reference'] }}@endif</dd></div>
            <div><dt class="text-muted">{{ __('payables.payment.paid_from') }}</dt><dd class="m-0">{{ $account }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.voucher.settled') }}</dt><dd class="m-0 tabular-nums">{{ $voucher['settled'] }}</dd></div>
            @if ($voucher['withheld'] !== null)
                <div><dt class="text-muted">{{ __('payables.voucher.withheld') }}</dt><dd class="m-0 tabular-nums">{{ $voucher['withheld'] }}</dd></div>
            @endif
            <div><dt class="text-muted">{{ __('payables.voucher.total') }}</dt><dd class="m-0 tabular-nums font-semibold">{{ $voucher['total'] }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.voucher.in_words') }}</dt><dd class="m-0">{{ $voucher['inWords'] }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.voucher.recorded_by') }}</dt><dd class="m-0">{{ $voucher['recordedBy'] }}</dd></div>
        </dl>

        <div class="ui-table-wrap">
            <table class="ui-table">
                <caption class="sr-only">{{ __('payables.payments.bills') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('payables.voucher.bill') }}</th>
                        <th scope="col">{{ __('payables.voucher.bill_date') }}</th>
                        <th scope="col">{{ __('payables.voucher.for') }}</th>
                        <th scope="col" class="text-right">{{ __('payables.voucher.amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($voucher['bills'] as $row)
                        <tr wire:key="bill-{{ $row['id'] }}">
                            <td><a href="{{ route('payables.bills.show', ['school' => $school, 'bill' => $row['id']]) }}" class="underline">{{ $row['number'] }}</a></td>
                            <td>{{ $row['date'] }}</td>
                            <td>{{ $row['description'] }}</td>
                            <td class="text-right tabular-nums">{{ $row['amount'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @error('formError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror

        <div class="flex flex-wrap justify-end gap-2">
            @if ($canOpen)
                <button type="button" class="ui-btn" wire:click="openVoucher">{{ __('payables.payments.open_voucher') }}</button>
            @endif
            @if ($canVoid)
                <button type="button" class="ui-btn ui-btn-danger" wire:click="askVoid">{{ __('payables.payments.void') }}</button>
            @endif
        </div>

        @if ($asking === 'void')
            <x-ui::confirm-dialog :message="$voidConfirm" :reason="true" :danger="true" confirm="void" cancel="stopAsking" :confirm-label="__('payables.payments.void')" />
        @endif
    </div>
</x-ui::form-page>
