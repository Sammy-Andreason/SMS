{{-- The reminders log (Livewire\RemindersLog): every reminder, newest day first, a page at a time; back to the settings. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.reminders.eyebrow')" :title="__('fees.reminders.log_title')" :subtitle="__('fees.reminders.log_intro')">
        <x-slot:actions>
            <a href="{{ $settingsUrl }}" class="ui-btn">{{ __('fees.reminders.open_settings') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::table :table="$table" />
</div>
