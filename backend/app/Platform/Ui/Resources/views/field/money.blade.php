@props(['name', 'label', 'hint' => null, 'required' => false, 'full' => false, 'modifier' => ''])
{{-- An amount typed in ngultrum (`14,000` or `14000.50`), held as a string and read on save with HandlesFieldErrors::money(). --}}
<x-ui::field.input type="text" :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" :modifier="$modifier" :prefix="\App\Platform\Money\Money::SYMBOL" input-class="text-right tabular-nums" {{ $attributes->merge(['inputmode' => 'decimal', 'autocomplete' => 'off']) }} />
