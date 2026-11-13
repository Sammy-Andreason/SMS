@props(['name', 'label', 'hint' => null, 'full' => false])
@php($id = \Illuminate\Support\Str::slug(str_replace(['.', '[', ']'], '-', $name)))
<div @class(['flex flex-col gap-1', 'md:col-span-2' => $full])>
    <label class="flex items-center gap-2 text-[13px] font-medium text-ink" for="{{ $id }}">
        <input type="checkbox" id="{{ $id }}" class="size-4 accent-accent" wire:model="{{ $name }}"
            @error($name) aria-invalid="true" @enderror
            aria-describedby="@error($name){{ $id }}-error @enderror{{ $hint ? $id.'-hint' : '' }}" {{ $attributes }}>
        {{ $label }}
    </label>
    @if ($hint)
        <span id="{{ $id }}-hint" class="ui-hint">{{ $hint }}</span>
    @endif
    @error($name)
        <span id="{{ $id }}-error" class="ui-error">{{ $message }}</span>
    @enderror
</div>
