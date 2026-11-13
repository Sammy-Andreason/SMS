<div class="flex flex-col gap-4">
    <h1 class="m-0 text-2xl">{{ __('identity.web.choose_title') }}</h1>

    @if ($schools === [])
        <p class="m-0 text-muted">{{ __('identity.web.not_linked_body') }}</p>
    @else
        <ul class="m-0 flex list-none flex-col gap-2 p-0">
            @foreach ($schools as $school)
                <li>
                    <a href="{{ route('school.home', ['school' => $school]) }}" class="ui-btn w-full justify-between">
                        <span>{{ $school->name }}</span>
                        <span aria-hidden="true">→</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ url('/logout') }}">
        @csrf
        <button type="submit" class="ui-btn ui-btn-ghost ui-btn-sm">{{ __('ui.shell.sign_out') }}</button>
    </form>
</div>
