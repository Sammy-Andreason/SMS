@props(['pack' => null])
{{--
    The month-end pack panel (Livewire\Concerns\OffersMonthEndPack): $pack is the screen's packState(), null when the
    user may not see the reports. Each closed month, latest first, with a button that queues its pack; while it is
    prepared the panel polls, then offers Download, or says it failed.
--}}
@if ($pack !== null)
    <section {{ $attributes->class('ui-panel flex flex-col gap-3') }} aria-labelledby="month-end-pack">
        <h2 id="month-end-pack" class="m-0 text-lg font-semibold">{{ __('ledger.pack.title') }}</h2>
        <p class="m-0 text-muted">{{ __('ledger.pack.intro') }}</p>
        @if ($pack['months'] === [])
            <p class="m-0 text-muted">{{ __('ledger.pack.none_closed') }}</p>
        @else
            <ul class="m-0 flex list-none flex-wrap gap-2 p-0">
                @foreach ($pack['months'] as $id => $month)
                    <li wire:key="pack-{{ $id }}">
                        <button type="button" class="ui-btn ui-btn-sm" wire:click="requestPack('{{ $id }}')" wire:loading.attr="disabled"
                            aria-label="{{ __('ledger.pack.button_for', ['month' => $month]) }}">{{ __('ledger.pack.button') }}: {{ $month }}</button>
                    </li>
                @endforeach
            </ul>
        @endif

        @if (in_array($pack['status'], ['queued', 'running'], true))
            <p class="ui-note m-0" wire:poll.2s role="status">{{ __('ui.export.preparing') }}</p>
        @elseif ($pack['status'] === 'done')
            <div><button type="button" class="ui-btn ui-btn-primary" wire:click="downloadPack">{{ __('ui.export.download') }}</button></div>
        @elseif ($pack['status'] === 'failed')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ __('ui.export.failed') }}</p>
        @endif
    </section>
@endif
