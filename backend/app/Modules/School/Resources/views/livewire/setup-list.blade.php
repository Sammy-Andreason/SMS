{{--
    A School setup list: the page header, the setup tabs, an optional year picker (sections), and the kit table.
    $tab, $table (TableView), $addUrl (null when the user may not add), $addLabel, and optionally $years/$year.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('school.setup.eyebrow')" :title="__('school.setup.title')" :subtitle="__('school.setup.subtitle')" />
    <x-school::setup.tabs :current="$tab" />

    <x-ui::flash />

    <div class="flex flex-wrap items-end gap-2">
        @isset($years)
            <x-ui::field.select name="year" :label="__('school.setup.sections.year')" :options="$years" :placeholder="false" live />
        @endisset
        <span class="flex-1"></span>
        @if ($addUrl !== null)
            <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __($addLabel) }}</a>
        @endif
    </div>

    <x-ui::table :table="$table" />
</div>
