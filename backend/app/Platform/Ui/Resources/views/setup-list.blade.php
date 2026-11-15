@props(['eyebrow', 'title', 'subtitle' => null, 'table', 'addUrl' => null, 'addLabel' => null])
{{--
    A setup list screen: the page header, optional tabs (the `tabs` slot), the flash, the add button ($addUrl null
    when the user may not add; $addLabel already translated) and the kit table ($table, a TableView).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="$eyebrow" :title="$title" :subtitle="$subtitle" />
    {{ $tabs ?? '' }}

    <x-ui::flash />

    @if ($addUrl !== null)
        <div class="flex flex-wrap items-end gap-2">
            <span class="flex-1"></span>
            <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ $addLabel }}</a>
        </div>
    @endif

    <x-ui::table :table="$table" />
</div>
