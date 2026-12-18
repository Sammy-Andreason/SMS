{{--
    The school calendar setup tab: the weekdays the school teaches, the form that adds (or edits) a holiday or a
    break, and the kit table of the school's closures. $table, $weekdayOptions, $kindOptions,
    $closedForOptions (who is off: everyone, or students only).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('school.setup.eyebrow')" :title="__('school.setup.title')" :subtitle="__('school.setup.subtitle')" />
    <x-school::setup.tabs current="calendar" />

    <x-ui::flash />

    <section class="ui-panel flex flex-col gap-3" aria-labelledby="calendar-weekdays">
        <h2 id="calendar-weekdays" class="text-[15px] font-semibold">{{ __('school.calendar.weekdays_title') }}</h2>
        <x-ui::form submit="saveWeekdays" :submit-label="__('school.calendar.weekdays_save')">
            <x-ui::field.checkboxes name="weekdays" :label="__('school.calendar.weekdays')" :options="$weekdayOptions" :hint="__('school.calendar.weekdays_hint')" />
        </x-ui::form>
    </section>

    <section class="ui-panel flex flex-col gap-3" aria-labelledby="calendar-closure">
        <h2 id="calendar-closure" class="text-[15px] font-semibold">{{ $closureId === null ? __('school.calendar.add') : __('school.calendar.edit_title', ['name' => $name]) }}</h2>
        <x-ui::form submit="save" :submit-label="$closureId === null ? __('school.calendar.add') : __('ui.form.save')">
            <x-ui::field.text name="name" :label="__('school.calendar.name')" required />
            <x-ui::field.select name="kind" :label="__('school.calendar.kind')" :options="$kindOptions" :placeholder="false" required />
            <x-ui::field.select name="closedFor" :label="__('school.calendar.closed_for')" :options="$closedForOptions" :placeholder="false" :hint="__('school.calendar.closed_for_hint')" required />
            <x-ui::field.date name="firstDay" :label="__('school.calendar.first_day')" required />
            <x-ui::field.date name="lastDay" :label="__('school.calendar.last_day')" :hint="__('school.calendar.last_day_hint')" required />
            @if ($closureId !== null)
                <x-slot:secondary>
                    <button type="button" class="ui-btn ui-btn-danger" wire:click="askDelete">{{ __('school.calendar.delete') }}</button>
                    <button type="button" class="ui-btn" wire:click="cancelEdit">{{ __('school.calendar.cancel_edit') }}</button>
                </x-slot:secondary>
            @endif
        </x-ui::form>
        @if ($confirmingDelete)
            <div class="ui-note ui-note-bad flex flex-wrap items-center gap-3" role="alertdialog" aria-labelledby="calendar-delete-confirm">
                <p id="calendar-delete-confirm" class="m-0 flex-1">{{ __('school.calendar.delete_confirm') }}</p>
                <button type="button" class="ui-btn" wire:click="$set('confirmingDelete', false)">{{ __('school.calendar.cancel_edit') }}</button>
                <button type="button" class="ui-btn ui-btn-danger" wire:click="deleteClosure">{{ __('school.calendar.delete') }}</button>
            </div>
        @endif
    </section>

    <x-ui::table :table="$table" />
</div>
