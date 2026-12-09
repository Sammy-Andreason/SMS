{{--
    One payment's receipt (Payments\Receipt): the stored PDF in a frame, Print (the receipt just recorded only) and
    Reprint (audited), both printing that frame. A Reprint that stored the first PDF reloads the frame and prints it
    once loaded. Livewire leaves the frame alone (wire:ignore), so a render never resets what it shows; a void reloads
    it (`receipt-voided`), and it then shows the VOID copy. Void, for whoever may, asks for a reason in the kit's
    confirm dialog. An opening credit ($opening, C15) is no money received: what it is, and Void, but no receipt frame,
    print or reprint (review M3).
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
    <x-ui::page-header :eyebrow="__('fees.payments.eyebrow')" :title="$opening ? __('fees.opening.credit_page_title', ['number' => $payment->receipt_no]) : __('fees.payments.receipt.title', ['receipt' => $payment->receipt_no])">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('fees.payments.receipt.back') }}</a>
            @if ($justRecorded && ! $opening)
                <button type="button" class="ui-btn" x-on:click="printViewer()">{{ __('fees.payments.receipt.print') }}</button>
            @endif
            @if ($printUrl !== null)
                {{-- The receipt shown by the browser in a new tab (live test M6). --}}
                <a href="{{ $printUrl }}" target="_blank" rel="noopener" class="ui-btn">{{ __('fees.payments.receipt.open_tab') }}</a>
            @endif
            @if ($canVoid)
                <button type="button" class="ui-btn ui-btn-danger" wire:click="askVoid">{{ __('fees.payments.receipt.void') }}</button>
            @endif
            @unless ($opening)
                <button type="button" class="ui-btn ui-btn-primary" wire:click="reprint" title="{{ __('fees.payments.receipt.reprint_hint') }}">{{ __('fees.payments.receipt.reprint') }}</button>
            @endunless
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
    @if ($opening)
        <section class="ui-panel flex flex-col gap-3">
            <p class="ui-note m-0" role="status">{{ __('fees.opening.credit_not_a_receipt') }}</p>
            <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
                <dt class="text-muted">{{ __('fees.opening.student') }}</dt>
                <dd class="m-0">{{ $payment->lines->map(fn ($line) => $line->student->fullName())->implode(', ') }}</dd>
                <dt class="text-muted">{{ __('fees.opening.amount') }}</dt>
                <dd class="m-0 tabular-nums">{{ $amount }}</dd>
                <dt class="text-muted">{{ __('fees.opening.credit_on') }}</dt>
                <dd class="m-0">{{ $payment->received_on->format('j M Y') }}</dd>
            </dl>
        </section>
    @else
        @if ($payment->receipt_file_id === null && $payment->voided_at === null)
            <p class="ui-note ui-note-warn m-0" role="status">{{ __('fees.receipt.print_view') }}</p>
        @endif

        <iframe wire:ignore x-ref="viewer" src="{{ $printUrl }}" x-on:load="loaded()" title="{{ __('fees.payments.receipt.title', ['receipt' => $payment->receipt_no]) }}" class="ui-panel h-[75vh] w-full p-0"></iframe>
    @endif

    <x-ui::void-dialog :asking="$asking" :message="__('fees.payments.receipt.void_confirm', ['receipt' => $payment->receipt_no, 'amount' => $amount])"
        :label="__('fees.payments.receipt.void_confirm_label')" />
</div>
