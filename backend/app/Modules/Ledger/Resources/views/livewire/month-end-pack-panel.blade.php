{{--
    The month-end pack panel (Livewire\MonthEndPackPanel): each closed month, latest first, with a button that queues
    its pack; while it is prepared the panel polls by itself, then offers Download, or says it failed.
--}}
<section class="ui-panel flex flex-col gap-3" aria-labelledby="month-end-pack">
    <h2 id="month-end-pack" class="m-0 text-lg font-semibold">{{ __('ledger.pack.title') }}</h2>
    <p class="m-0 text-muted">{{ __('ledger.pack.intro') }}</p>
    @error('pack')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror
    @if ($months === [])
        <p class="m-0 text-muted">{{ __('ledger.pack.none_closed') }}</p>
    @else
        <ul class="m-0 flex list-none flex-wrap gap-2 p-0">
            @foreach ($months as $id => $month)
                <li wire:key="pack-{{ $id }}">
                    <button type="button" class="ui-btn ui-btn-sm" wire:click="requestPack('{{ $id }}')" wire:loading.attr="disabled"
                        aria-label="{{ __('ledger.pack.button_for', ['month' => $month]) }}">{{ __('ledger.pack.button') }}: {{ $month }}</button>
                </li>
            @endforeach
        </ul>
    @endif

    @if (in_array($status, ['queued', 'running'], true))
        <p class="ui-note m-0" wire:poll.2s role="status">{{ __('ui.export.preparing') }}</p>
        @if ($stale)
            {{-- Still waiting two minutes on: the background worker may be down (live test M12). --}}
            <p class="ui-note ui-note-warn m-0" role="status">{{ __('ui.export.still_waiting') }}</p>
        @endif
    @elseif ($status === 'done')
        <div><button type="button" class="ui-btn ui-btn-primary" wire:click="downloadPack">{{ __('ui.export.download') }}</button></div>
    @elseif ($status === 'failed')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ __('ui.export.failed') }}</p>
    @endif
</section>
