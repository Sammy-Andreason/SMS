@props(['title', 'subtitle' => null, 'eyebrow' => null])
{{-- A screen's heading: title, optional subtitle, and an actions slot on the right. --}}
<header {{ $attributes->class('flex flex-wrap items-end justify-between gap-3.5') }}>
    <div>
        @if ($eyebrow)
            <p class="ui-eyebrow">{{ $eyebrow }}</p>
        @endif
        <h1 class="m-0 text-[28px] leading-tight text-balance">{{ $title }}</h1>
        @if ($subtitle)
            <p class="mt-1 max-w-[68ch] text-muted">{{ $subtitle }}</p>
        @endif
    </div>
    @isset($actions)
        <div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>
    @endisset
</header>
