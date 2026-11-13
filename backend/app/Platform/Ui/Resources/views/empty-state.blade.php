@props(['title', 'body' => null])
{{-- Shown where a list or a screen has nothing yet; the default slot takes an optional action. --}}
<div {{ $attributes->class('ui-panel flex flex-col items-center gap-2 py-10 text-center') }} role="status">
    <h2 class="m-0 text-lg">{{ $title }}</h2>
    @if ($body)
        <p class="m-0 max-w-[60ch] text-muted">{{ $body }}</p>
    @endif
    @if ($slot->isNotEmpty())
        <div class="mt-2">{{ $slot }}</div>
    @endif
</div>
