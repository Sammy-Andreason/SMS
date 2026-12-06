{{--
    The Payables start page. Before Books setup ($booksReady false): a note, and the link to Books setup for whoever
    may run it. Then: on ($on), the links to the suppliers, the bills and the opening bills ($billsUrl, $openingUrl, for whoever enters bills), Pay bills and the payments ($payUrl, $paymentsUrl, for whoever pays), petty cash ($pettyCashUrl); switched off by the school admin ($switchedOff), a note;
    never switched, the button that switches it on.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('payables.eyebrow')" :title="__('payables.start.title')" :subtitle="__('payables.start.subtitle')" />

    <x-ui::flash />

    <section class="ui-panel flex flex-col gap-3">
        @if (! $booksReady)
            <p class="ui-note ui-note-warn m-0">{{ __('payables.start.books_first') }}</p>
            @if ($booksUrl !== null)
                <div><a href="{{ $booksUrl }}" class="ui-btn ui-btn-primary">{{ __('payables.start.open_books') }}</a></div>
            @endif
        @elseif ($on)
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="m-0 text-[18px]">{{ __('payables.start.on_title') }}</h2>
                <span class="ui-pill ui-pill-good">{{ __('payables.start.on') }}</span>
            </div>
            <p class="m-0 text-muted">{{ __('payables.start.on_intro') }}</p>
            <div class="flex flex-wrap gap-2">
                <a href="{{ $suppliersUrl }}" class="ui-btn ui-btn-primary">{{ __('payables.start.open_suppliers') }}</a>
                @if ($billsUrl !== null)
                    <a href="{{ $billsUrl }}" class="ui-btn">{{ __('payables.start.open_bills') }}</a>
                @endif
                @if ($openingUrl !== null)
                    <a href="{{ $openingUrl }}" class="ui-btn">{{ __('payables.opening.title') }}</a>
                @endif
                @if ($payUrl !== null)
                    <a href="{{ $payUrl }}" class="ui-btn">{{ __('payables.pay.title') }}</a>
                @endif
                @if ($paymentsUrl !== null)
                    <a href="{{ $paymentsUrl }}" class="ui-btn">{{ __('payables.payments.title') }}</a>
                @endif
                @if ($pettyCashUrl !== null)
                    <a href="{{ $pettyCashUrl }}" class="ui-btn">{{ __('payables.petty_cash.title') }}</a>
                @endif
            </div>
        @elseif ($switchedOff)
            <p class="ui-note ui-note-warn m-0">{{ __($ledgerOn ? 'payables.start.off_hint' : 'payables.start.ledger_off_hint') }}</p>
        @else
            <p class="m-0">{{ __('payables.start.intro') }}</p>
            <div><button type="button" class="ui-btn ui-btn-primary" wire:click="save">{{ __('payables.start.switch_on') }}</button></div>
        @endif
        @error('formError')
            <p class="ui-note ui-note-warn m-0" role="alert">{{ $message }}</p>
        @enderror
    </section>
</div>
