@props(['tabs', 'labels', 'current', 'label', 'model' => 'tab', 'urls' => null])
{{--
    A screen's tabs; $labels holds each key's text. Each sets the screen's $model property to its key, or, with
    $urls (key => URL), each is a link to its own page.
--}}
<nav class="flex flex-wrap gap-1 border-b border-line" aria-label="{{ $label }}">
    @foreach ($tabs as $key)
        @php($classes = ['-mb-px border-b-2 px-3 py-2 text-[13.5px] font-semibold', 'border-accent text-accent' => $current === $key, 'border-transparent text-muted hover:text-ink' => $current !== $key])
        @if ($urls !== null)
            <a href="{{ $urls[$key] }}" @class($classes) @if ($current === $key) aria-current="page" @endif>{{ $labels[$key] }}</a>
        @else
            <button type="button" wire:click="$set(@js($model), @js($key))" @class($classes)
                @if ($current === $key) aria-current="page" @endif>{{ $labels[$key] }}</button>
        @endif
    @endforeach
</nav>
