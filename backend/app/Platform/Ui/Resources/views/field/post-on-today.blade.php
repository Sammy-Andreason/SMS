@props([
    'offer',
    'label',
    'hint',
])
{{--
    "Post on today's date instead" (Platform\Ui\Forms\OffersPostOnToday): the toggle, shown only once it is offered.
    $label and $hint are already translated.
--}}
@if ($offer)
    <x-ui::field.toggle name="postOnToday" :label="$label" :hint="$hint" />
@endif
