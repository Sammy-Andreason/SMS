@props(['name', 'label', 'hint' => null, 'required' => false, 'full' => false])
<x-ui::field.input type="email" :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" {{ $attributes->merge(['autocomplete' => 'email']) }} />
