{{--
    Every staff member's leave balances (Balances\Index): the year picker ($years, the chosen one in `year`), Grant now
    for leave.types.manage holders ($mayGrant) behind its confirm dialog, a note while the school has never granted
    ($neverGranted), a note when the year shown has ended ($closedYear, its name), then the staff table ($table), one
    column per leave type.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('leave.eyebrow')" :title="__('leave.balances.title')" :subtitle="__('leave.balances.intro')">
        @if ($mayGrant)
            <x-slot:actions>
                <button type="button" class="ui-btn ui-btn-primary" wire:click="askGrant">{{ __('leave.balances.grant_now') }}</button>
            </x-slot:actions>
        @endif
    </x-ui::page-header>
    <x-ui::flash />
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($asking === 'grant')
        <x-ui::confirm-dialog :message="__('leave.balances.grant_confirm', ['year' => $currentYear])" :warning="__('leave.balances.grant_warning')"
            confirm="confirmGrant" cancel="stopAsking" :confirm-label="__('leave.balances.grant_now')" />
    @endif

    @if ($neverGranted)
        <p class="ui-note ui-note-warn m-0">{{ __('leave.balances.never_granted') }}</p>
    @endif

    <div class="flex flex-wrap items-end gap-2">
        <x-ui::field.select name="year" :label="__('leave.balances.year')" :options="$years" :placeholder="false" live />
    </div>

    @if ($closedYear !== null)
        <p class="ui-note m-0">{{ __('leave.balances.year_closed', ['year' => $closedYear]) }}</p>
    @endif

    <x-ui::table :table="$table" />
</div>
