{{--
    The Banking start page. Before Books setup ($booksReady false): a note, and the link to Books setup for whoever may
    run it. Then: on ($on), the links to the bank accounts, the transfer and adjustment forms ($transferUrl,
    $adjustmentUrl, for whoever records them) and the two lists; switched off by the school admin ($switchedOff), a
    note; never switched, the button that switches it on.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('banking.eyebrow')" :title="__('banking.start.title')" :subtitle="__('banking.start.subtitle')" />

    <x-ui::flash />

    <section class="ui-panel flex flex-col gap-3">
        @if (! $booksReady)
            <p class="ui-note ui-note-warn m-0">{{ __('banking.start.books_first') }}</p>
            @if ($booksUrl !== null)
                <div><a href="{{ $booksUrl }}" class="ui-btn ui-btn-primary">{{ __('banking.start.open_books') }}</a></div>
            @endif
        @elseif ($on)
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="m-0 text-[18px]">{{ __('banking.start.on_title') }}</h2>
                <span class="ui-pill ui-pill-good">{{ __('banking.start.on') }}</span>
            </div>
            <p class="m-0 text-muted">{{ __('banking.start.on_intro') }}</p>
            <div class="flex flex-wrap gap-2">
                <a href="{{ $accountsUrl }}" class="ui-btn ui-btn-primary">{{ __('banking.accounts.title') }}</a>
                @if ($transferUrl !== null)
                    <a href="{{ $transferUrl }}" class="ui-btn">{{ __('banking.transfer.title') }}</a>
                @endif
                @if ($adjustmentUrl !== null)
                    <a href="{{ $adjustmentUrl }}" class="ui-btn">{{ __('banking.adjustment.title') }}</a>
                @endif
                <a href="{{ $transfersUrl }}" class="ui-btn">{{ __('banking.transfers.title') }}</a>
                <a href="{{ $adjustmentsUrl }}" class="ui-btn">{{ __('banking.adjustments.title') }}</a>
            </div>
        @elseif ($switchedOff)
            <p class="ui-note ui-note-warn m-0">{{ __($ledgerOn ? 'banking.start.off_hint' : 'banking.start.ledger_off_hint') }}</p>
        @else
            <p class="m-0">{{ __('banking.start.intro') }}</p>
            <div><button type="button" class="ui-btn ui-btn-primary" wire:click="save">{{ __('banking.start.switch_on') }}</button></div>
        @endif
        @error('formError')
            <p class="ui-note ui-note-warn m-0" role="alert">{{ $message }}</p>
        @enderror
    </section>
</div>
