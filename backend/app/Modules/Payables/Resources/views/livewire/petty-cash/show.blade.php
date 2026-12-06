{{--
    One petty cash voucher (PettyCash\Show): its details, the float ($float) and the account charged ($expense), its
    journal ($journal, linked by $journalUrl for whoever may open it), a voided one's note ($voidedNote); the receipt
    ($canReceipt); Void with its confirm dialog and reason ($canVoid, $voidConfirm).
--}}
<x-ui::form-page :eyebrow="__('payables.eyebrow')" :title="__('payables.petty_cash.page_title', ['voucher' => $voucher->voucher_no])" :back-url="$backUrl" :back-label="$backLabel">
    <div class="flex flex-col gap-4">
        <x-ui::flash />

        @if ($voidedNote !== null)
            <p class="ui-note m-0" role="status">{{ $voidedNote }}</p>
        @elseif ($journal !== null)
            <p class="ui-note ui-note-good m-0" role="status">
                @if ($journalUrl !== null)
                    <a href="{{ $journalUrl }}" class="underline">{{ __('payables.petty_cash.posted', ['journal' => $journal['journal_no']]) }}</a>
                @else
                    {{ __('payables.petty_cash.posted', ['journal' => $journal['journal_no']]) }}
                @endif
            </p>
        @endif

        <dl class="m-0 grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
            <div><dt class="text-muted">{{ __('payables.petty_cash.payee') }}</dt><dd class="m-0">{{ $voucher->payee }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.petty_cash.description') }}</dt><dd class="m-0">{{ $voucher->description }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.petty_cash.spent_on') }}</dt><dd class="m-0">{{ $voucher->spent_on->format('j M Y') }}</dd></div>
            @if (! $voucher->entry_date->equalTo($voucher->spent_on))
                <div><dt class="text-muted">{{ __('payables.payment.entry_date') }}</dt><dd class="m-0">{{ $voucher->entry_date->format('j M Y') }}</dd></div>
            @endif
            <div><dt class="text-muted">{{ __('payables.petty_cash.float_account') }}</dt><dd class="m-0">{{ $float }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.petty_cash.expense_account') }}</dt><dd class="m-0">{{ $expense }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.petty_cash.amount') }}</dt><dd class="m-0 tabular-nums font-semibold">{{ $voucher->amount->format() }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.voucher.recorded_by') }}</dt><dd class="m-0">{{ $voucher->recordedBy->display_name }}</dd></div>
            <div>
                <dt class="text-muted">{{ __('payables.petty_cash.receipt') }}</dt>
                <dd class="m-0">
                    @if ($canReceipt)
                        <button type="button" class="ui-btn ui-btn-sm" wire:click="openReceipt">{{ __('payables.petty_cash.open_receipt') }}</button>
                    @elseif ($voucher->receipt_file_id === null)
                        {{ __('payables.petty_cash.no_receipt') }}
                    @else
                        {{ __('payables.petty_cash.receipt_held') }}
                    @endif
                </dd>
            </div>
        </dl>

        @error('formError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror

        @if ($canVoid)
            <div class="flex flex-wrap justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-danger" wire:click="askVoid">{{ __('payables.petty_cash.void') }}</button>
            </div>
        @endif

        @if ($asking === 'void')
            <x-ui::confirm-dialog :message="$voidConfirm" :reason="true" :danger="true" confirm="void" cancel="stopAsking" :confirm-label="__('payables.petty_cash.void')" />
        @endif
    </div>
</x-ui::form-page>
