{{-- Sign out: a POST to /logout. Extra classes go on the button. --}}
<form method="POST" action="{{ url('/logout') }}">
    @csrf
    <button type="submit" {{ $attributes->class('ui-btn ui-btn-sm') }}>{{ __('ui.shell.sign_out') }}</button>
</form>
