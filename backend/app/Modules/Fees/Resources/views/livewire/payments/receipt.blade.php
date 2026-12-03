{{--
    One payment's receipt (Payments\Receipt): the stored PDF in a frame, Print (the receipt just recorded only) and
    Reprint (audited), both printing that frame. A Reprint that stored the first PDF reloads the frame and prints it
    once loaded. Livewire leaves the frame alone (wire:ignore), so a render never resets what it shows; a void reloads
    it (`receipt-voided`), and it then shows the VOID copy. Void, for whoever may, asks for a reason in the kit's
    confirm dialog.
--}}
<div class="flex flex-col gap-5"
    x-data="{
        reloading: false,
        printViewer() { const frame = $refs.viewer; try { frame.contentWindow.focus(); frame.contentWindow.print() } catch (e) { window.open(frame.src, '_blank') } },
        reprinted(detail) { if (detail.reload) { this.reloading = true; $refs.viewer.src = detail.url } else { this.printViewer() } },
        loaded() { if (this.reloading) { this.reloading = false; this.printViewer() } },
    }"
    x-on:receipt-print.window="reprinted($event.detail)"
    x-on:receipt-voided.window="$refs.viewer.src = $event.detail.url">
    <x-ui::page-header :eyebrow="__('fees.payments.eyebrow')" :title="__('fees.payments.receipt.title', ['receipt' => $payment->receipt_no])">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('fees.payments.receipt.back') }}</a>
            @if ($justRecorded)
                <button type="button" class="ui-btn" x-on:click="printViewer()">{{ __('fees.payments.receipt.print') }}</button>
            @endif
            @if ($canVoid)
                <button type="button" class="ui-btn ui-btn-danger" wire:click="askVoid">{{ __('fees.payments.receipt.void') }}</button>
            @endif
            <button type="button" class="ui-btn ui-btn-primary" wire:click="reprint" title="{{ __('fees.payments.receipt.reprint_hint') }}">{{ __('fees.payments.receipt.reprint') }}</button>
        </x-slot:actions>
    </x-ui::page-header>

    @if ($payment->voided_at !== null)
        <p class="ui-note ui-note-bad m-0" role="status">{{ __('fees.payments.receipt.voided') }} {{ $voidedNote }}</p>
    @endif
    @if (session('status'))
        <p class="ui-note ui-note-good m-0" role="status">{{ session('status') }}</p>
    @endif
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror
    @if ($payment->receipt_file_id === null && $payment->voided_at === null)
        <p class="ui-note ui-note-warn m-0" role="status">{{ __('fees.receipt.print_view') }}</p>
    @endif

    <iframe wire:ignore x-ref="viewer" src="{{ $printUrl }}" x-on:load="loaded()" title="{{ __('fees.payments.receipt.title', ['receipt' => $payment->receipt_no]) }}" class="ui-panel h-[75vh] w-full p-0"></iframe>

    @if ($asking === 'void')
        <x-ui::confirm-dialog :message="__('fees.payments.receipt.void_confirm', ['receipt' => $payment->receipt_no, 'amount' => $amount])" :reason="true" :danger="true"
            confirm="void" cancel="stopAsking" :confirm-label="__('fees.payments.receipt.void_confirm_label')" />
    @endif
</div>
