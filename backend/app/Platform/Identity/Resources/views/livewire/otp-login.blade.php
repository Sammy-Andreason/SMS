<div class="flex flex-col gap-5">
    <div class="flex items-center gap-3">
        @if ($school !== null && ($logo = \App\Platform\Tenancy\SchoolLogo::url($school)) !== null)
            <img src="{{ $logo }}" alt="{{ __('ui.shell.logo_alt', ['school' => $school->name]) }}" class="size-12 rounded-full bg-white object-contain">
        @endif
        <div>
            @if ($school !== null)
                <p class="ui-eyebrow">{{ $school->name }}</p>
            @endif
            <h1 class="m-0 text-2xl">{{ __('identity.web.sign_in_title') }}</h1>
        </div>
    </div>

    @if (! $codeSent)
        <form wire:submit="requestCode" class="flex flex-col gap-4" novalidate>
            <p class="m-0 text-muted">{{ __('identity.web.sign_in_intro') }}</p>
            <div class="flex flex-col gap-1">
                <label class="ui-label" for="identifier">{{ __('identity.web.identifier_label') }}</label>
                <input id="identifier" type="email" class="ui-input" wire:model="identifier" autocomplete="username" autofocus
                    @error('identifier') aria-invalid="true" aria-describedby="identifier-error" @enderror>
                @error('identifier')
                    <span id="identifier-error" class="ui-error" role="alert">{{ $message }}</span>
                @enderror
            </div>
            <button type="submit" class="ui-btn ui-btn-primary justify-center" wire:loading.attr="disabled">{{ __('identity.web.send_code') }}</button>
        </form>
    @else
        {{--
            The code goes to verify() as an argument, read from the input when submitting: never component state.
            (Alpine's handler, with Alpine's $refs: in a wire: expression, $refs means Livewire's wire:ref.)
        --}}
        <form x-data x-on:submit.prevent="$wire.verify($refs.code.value)" class="flex flex-col gap-4" novalidate>
            <p class="ui-note ui-note-good m-0" role="status">{{ __('auth.code_sent_if_exists') }}</p>
            <div class="flex flex-col gap-1">
                <label class="ui-label" for="code">{{ __('identity.web.code_label') }}</label>
                <input id="code" x-ref="code" type="text" class="ui-input font-mono tracking-[0.3em]" inputmode="numeric" autocomplete="one-time-code" maxlength="{{ \App\Platform\Identity\SignIn::MAX_CODE_LENGTH }}" autofocus
                    @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
                @error('code')
                    <span id="code-error" class="ui-error" role="alert">{{ $message }}</span>
                @enderror
            </div>
            <button type="submit" class="ui-btn ui-btn-primary justify-center" wire:loading.attr="disabled">{{ __('identity.web.verify') }}</button>
            <button type="button" class="ui-btn ui-btn-ghost justify-center" wire:click="startAgain">{{ __('identity.web.use_another') }}</button>
        </form>
    @endif
</div>
