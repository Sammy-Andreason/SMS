@props([
    'message',
    'reason' => false,
    'danger' => false,
    'confirm' => 'confirmRowAction',
    'cancel' => 'cancelRowAction',
    'confirmLabel' => null,
])
{{--
    A modal asking to confirm an action, with an optional required reason. The message is already translated
    (it comes from the action). The reason binds to the component's `reason` property; its error shows under it.
--}}
<div class="fixed inset-0 z-30 grid place-items-center bg-[rgba(10,14,18,.38)] p-4" wire:key="confirm-dialog">
    <div class="ui-panel flex w-full max-w-[460px] flex-col gap-4 shadow-xl" role="alertdialog" aria-modal="true" aria-labelledby="confirm-dialog-message">
        <p id="confirm-dialog-message" class="m-0 text-[15px] font-semibold">{{ $message }}</p>

        @if ($reason)
            <label class="ui-label" for="confirm-dialog-reason">
                {{ __('ui.confirm.reason_label') }}
                <textarea id="confirm-dialog-reason" class="ui-input resize-y" rows="3" wire:model="reason"
                    @error('reason') aria-invalid="true" aria-describedby="confirm-dialog-reason-error" @enderror></textarea>
                <span class="ui-hint">{{ __('ui.confirm.reason_hint') }}</span>
                @error('reason')
                    <span id="confirm-dialog-reason-error" class="ui-error">{{ $message }}</span>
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
