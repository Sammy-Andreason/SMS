{{-- The status message of a save, if any: flashed for the next page (finishSave) or for this render (showSaved). --}}
@if (session('status'))
    <p {{ $attributes->class('ui-note m-0') }} role="status">{{ session('status') }}</p>
@endif
