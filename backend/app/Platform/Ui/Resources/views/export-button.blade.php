@props(['export' => null])
{{--
    The Export button of a kit table (WithExport): $export is the screen's exportState(), null when the user may not
    export. One button per format. A heavy export shows its run: polling while it is prepared, then a download link,
    or that it failed.
--}}
@if ($export !== null)
    <div {{ $attributes->class('inline-flex flex-wrap items-center gap-2') }}>
        @foreach ($export['formats'] as $format => $label)
            <button type="button" class="ui-btn" wire:click="export('{{ $format }}')" wire:loading.attr="disabled">
                {{ $label }}
            </button>
        @endforeach

        @if (in_array($export['status'], ['queued', 'running'], true))
            <span class="ui-note m-0" wire:poll.2s role="status">{{ __('ui.export.preparing') }}</span>
        @elseif ($export['status'] === 'done' && $export['url'] !== null)
            <a href="{{ $export['url'] }}" class="ui-btn ui-btn-primary">{{ __('ui.export.download') }}</a>
        @elseif ($export['status'] === 'failed')
            <span class="ui-note ui-note-bad m-0" role="alert">{{ __('ui.export.failed') }}</span>
        @endif
    </div>
@endif
