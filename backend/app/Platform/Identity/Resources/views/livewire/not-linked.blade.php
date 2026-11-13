<div class="flex flex-col gap-4">
    <h1 class="m-0 text-2xl">{{ __('identity.web.not_linked_title') }}</h1>
    <p class="m-0 text-muted">{{ __('identity.web.not_linked_body') }}</p>
    <form method="POST" action="{{ url('/logout') }}">
        @csrf
        <button type="submit" class="ui-btn ui-btn-sm">{{ __('ui.shell.sign_out') }}</button>
    </form>
</div>
