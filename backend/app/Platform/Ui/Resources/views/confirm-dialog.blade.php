@props([
    'message',
    'warning' => null,
    'reason' => false,
    'reasonRequired' => true,
    'reasonLabel' => null,
    'reasonHint' => null,
    'maxReason' => null,
    'danger' => false,
    'confirm' => 'confirmRowAction',
    'cancel' => 'cancelRowAction',
    'confirmLabel' => null,
])
{{--
    A modal asking to confirm an action, with an optional warning and an optional required reason. The message and
    the warning are already translated (they come from the action), as are the reason box's label and hint when given
    (the kit's "Reason" words otherwise). The reason binds to the component's `reason` property; its error shows
    under it. A reason is required unless $reasonRequired is false (an optional note): a required one carries the
    kit's `*` and aria-required, as a required form field does (browser test M12). The slot holds any other fields the question needs (an amount, a month), above the reason.

    Keyboard: while it is open, focus is held inside it (Alpine's x-trap, bundled with Livewire) and the page behind
    is hidden from assistive technology (x-trap.inert sets aria-hidden on everything else); it opens with focus on
    the reason box (or Cancel when there is none), Escape cancels, and closing gives focus back to the button that
    opened it.
--}}
<div class="fixed inset-0 z-30 grid place-items-center bg-[rgba(10,14,18,.38)] p-4" wire:key="confirm-dialog"
    x-data x-on:keydown.escape.window="$wire.{{ $cancel }}()">
    <div class="ui-panel flex w-full max-w-[460px] flex-col gap-4 shadow-xl" role="alertdialog" aria-modal="true"
        aria-labelledby="confirm-dialog-message" @if ($warning) aria-describedby="confirm-dialog-warning" @endif
        x-trap.noscroll.inert="true">
        <p id="confirm-dialog-message" class="m-0 text-[15px] font-semibold">{{ $message }}</p>

        @if ($warning)
            <p id="confirm-dialog-warning" class="ui-note ui-note-warn m-0">{{ $warning }}</p>
        @endif

        {{ $slot }}

        @if ($reason)
            <label class="ui-label" for="confirm-dialog-reason">
                <span>{{ $reasonLabel ?? __('ui.confirm.reason_label') }} @if ($reasonRequired)<span class="text-bad" aria-hidden="true">*</span>@endif</span>
                <textarea id="confirm-dialog-reason" class="ui-input resize-y" rows="3" wire:model="reason"
                    @if ($reasonRequired) aria-required="true" @endif
                    @if ($maxReason !== null) maxlength="{{ $maxReason }}" @endif
                    @error('reason') aria-invalid="true" aria-describedby="confirm-dialog-reason-error" @enderror></textarea>
                <span class="ui-hint">{{ $reasonHint ?? __('ui.confirm.reason_hint') }}</span>
                @error('reason')
                    <span id="confirm-dialog-reason-error" class="ui-error" role="alert">{{ $message }}</span>
                @enderror
            </label>
        @endif

        <div class="flex justify-end gap-2">
            <button type="button" class="ui-btn" wire:click="{{ $cancel }}">{{ __('ui.confirm.cancel') }}</button>
            <button type="button" @class(['ui-btn', 'ui-btn-danger-solid' => $danger, 'ui-btn-primary' => ! $danger]) wire:click="{{ $confirm }}">
                {{ $confirmLabel ?? __('ui.confirm.confirm') }}
            </button>
        </div>
    </div>
</div>
