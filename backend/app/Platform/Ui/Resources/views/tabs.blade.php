@props(['tabs', 'labels', 'current', 'label', 'model' => 'tab'])
{{-- A screen's tabs: each sets the screen's $model property to its key; $labels holds each key's text. --}}
<nav class="flex flex-wrap gap-1 border-b border-line" aria-label="{{ $label }}">
    @foreach ($tabs as $key)
        <button type="button" wire:click="$set(@js($model), @js($key))"
            @class(['-mb-px border-b-2 px-3 py-2 text-[13.5px] font-semibold', 'border-accent text-accent' => $current === $key, 'border-transparent text-muted hover:text-ink' => $current !== $key])
            @if ($current === $key) aria-current="page" @endif>{{ $labels[$key] }}</button>
    @endforeach
</nav>
