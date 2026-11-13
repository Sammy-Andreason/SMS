@props(['name', 'label', 'hint' => null, 'required' => false, 'full' => false])
<x-ui::field.input type="tel" :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" {{ $attributes->merge(['inputmode' => 'tel', 'autocomplete' => 'tel', 'placeholder' => '+975']) }} />
