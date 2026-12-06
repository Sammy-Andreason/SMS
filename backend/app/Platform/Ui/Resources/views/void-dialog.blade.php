@props([
    'asking',
    'message',
    'label',
])
{{--
    The Void dialog of a document page (Platform\Ui\Forms\VoidsFromDialog): the kit's confirm dialog with a required
    reason, open while the page asks `void`. $message and $label are already translated.
--}}
@if ($asking === 'void')
    <x-ui::confirm-dialog :message="$message" :reason="true" :danger="true" confirm="void" cancel="stopAsking" :confirm-label="$label" />
@endif
