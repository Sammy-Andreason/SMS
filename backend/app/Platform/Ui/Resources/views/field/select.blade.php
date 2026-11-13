@props(['name', 'label', 'options' => [], 'hint' => null, 'required' => false, 'full' => false, 'placeholder' => null])
{{-- $options: value => label (already translated). --}}
@php($id = \Illuminate\Support\Str::slug(str_replace(['.', '[', ']'], '-', $name)))
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full">
    <select id="{{ $id }}" class="ui-input" wire:model="{{ $name }}" @required($required)
        @error($name) aria-invalid="true" @enderror
        aria-describedby="@error($name){{ $id }}-error @enderror{{ $hint ? $id.'-hint' : '' }}" {{ $attributes }}>
        <option value="">{{ $placeholder ?? __('ui.form.choose') }}</option>
        @foreach ($options as $value => $optionLabel)
            <option value="{{ $value }}">{{ $optionLabel }}</option>
        @endforeach
    </select>
</x-ui::field.frame>
