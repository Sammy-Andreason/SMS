@props(['tab', 'title', 'backUrl'])
{{-- A School setup form page: header with a back link, the setup tabs, and the form (the slot) in a panel. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('school.setup.title')" :title="$title">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('school.setup.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <x-school::setup.tabs :current="$tab" />
    <div class="ui-panel">
        {{ $slot }}
    </div>
</div>
