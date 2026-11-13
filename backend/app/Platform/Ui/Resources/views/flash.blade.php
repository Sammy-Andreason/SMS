{{-- The status message a save flashed for the next page (finishSave), if any. --}}
@if (session('status'))
    <p {{ $attributes->class('ui-note m-0') }} role="status">{{ session('status') }}</p>
@endif
