{{--
    A Fees setup list: the page header, the setup tabs and the kit table. $tab, $table (TableView), $addUrl (null when
    the user may not add), $addLabel, $intro.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.setup.title')" :subtitle="__($intro)" />
    <x-fees::setup.tabs :current="$tab" />

    <x-ui::flash />

    <div class="flex flex-wrap items-end gap-2">
        <span class="flex-1"></span>
        @if ($addUrl !== null)
            <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __($addLabel) }}</a>
        @endif
    </div>

    <x-ui::table :table="$table" />
</div>
