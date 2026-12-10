{{--
    The status message of a save, if any: flashed for the next page (finishSave) or for this render (showSaved). With it,
    a link to the document the save made, when it flashed one for this page (NextPageDocument, live re-test N4).
--}}
@php($nextDocument = \App\Platform\Ui\NextPageDocument::current())
@if (session('status'))
    <p {{ $attributes->class('ui-note m-0') }} role="status">
        {{ session('status') }}
        @if ($nextDocument !== null)
            <a href="{{ $nextDocument['link'] }}" class="font-semibold underline">{{ $nextDocument['label'] }}</a>
        @endif
    </p>
@endif
