@props(['eyebrow', 'title', 'backUrl', 'backLabel', 'subtitle' => null])
{{-- A form screen: the page header (an optional subtitle) with a back link, optional tabs (the `tabs` slot), and the form (the slot) in a panel. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="$eyebrow" :title="$title" :subtitle="$subtitle">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ $backLabel }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    {{ $tabs ?? '' }}
    <div class="ui-panel">
        {{ $slot }}
    </div>
</div>
