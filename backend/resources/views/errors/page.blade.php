{{--
    The staff web's error page (Platform\Ui\ErrorPage, browser test M20): the school's look, its name when the viewer
    is in it, $title and $body (translated), then the way back: the school's home when they may open it, and their
    schools (or sign-in for a guest).
--}}
@php($links = app(\App\Platform\Ui\ErrorPage::class)->links())
<x-ui::layouts.guest>
    <div class="flex flex-col gap-3">
        <p class="ui-eyebrow m-0">{{ $links['school'] ?? __('ui.app_name') }}</p>
        <h1 class="m-0 text-[22px] leading-tight">{{ $title }}</h1>
        <p class="m-0 text-muted">{{ $body }}</p>
        <div class="mt-2 flex flex-wrap gap-2">
            @if ($links['homeUrl'] !== null)
                <a href="{{ $links['homeUrl'] }}" class="ui-btn ui-btn-primary">{{ __('ui.error.school_home') }}</a>
            @endif
            <a href="{{ $links['backUrl'] }}" @class(['ui-btn', 'ui-btn-primary' => $links['homeUrl'] === null])>{{ $links['backLabel'] }}</a>
        </div>
    </div>
</x-ui::layouts.guest>
