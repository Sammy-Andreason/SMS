@props(['name', 'label', 'hint' => null, 'required' => false, 'full' => false])
@php($id = \Illuminate\Support\Str::slug(str_replace(['.', '[', ']'], '-', $name)))
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full">
    <input type="tel" id="{{ $id }}" class="ui-input" wire:model="{{ $name }}" inputmode="tel" autocomplete="tel" placeholder="+975"
        @required($required)
        @error($name) aria-invalid="true" @enderror
        aria-describedby="@error($name){{ $id }}-error @enderror{{ $hint ? $id.'-hint' : '' }}"
        {{ $attributes }}>
</x-ui::field.frame>
