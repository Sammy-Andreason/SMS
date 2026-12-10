{{--
    The status message of a save, if any: flashed for the next page (finishSave) or for this render (showSaved). With it,
    a button to the document the save made, when it flashed one for this page (NextPageDocument, live re-test N4, N7): a
    link that opens it in a new tab on the person's click, which a browser never blocks.
--}}
@php($nextDocument = \App\Platform\Ui\NextPageDocument::current())
@if (session('status'))
    <p {{ $attributes->class('ui-note m-0') }} role="status">
        {{ session('status') }}
        @if ($nextDocument !== null)
            <a href="{{ $nextDocument['url'] }}" target="_blank" rel="noopener" class="ui-btn ui-btn-sm ml-2">{{ $nextDocument['label'] }}</a>
        @endif
    </p>
@endif
