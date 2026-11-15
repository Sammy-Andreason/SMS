{{--
    A screen that is a page header and one kit table: $title (translation key), $table (TableView), and optionally
    $eyebrow and $subtitle (translation keys), $addUrl with $addLabel (an Add button; null $addUrl shows none), and
    $export (WithExport::exportState(), the Export button; null shows none).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="isset($eyebrow) ? __($eyebrow) : null" :title="__($title)" :subtitle="isset($subtitle) ? __($subtitle) : null">
        @if (($addUrl ?? null) !== null || ($export ?? null) !== null)
            <x-slot:actions>
                <x-ui::export-button :export="$export ?? null" />
                @if (($addUrl ?? null) !== null)
                    <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __($addLabel) }}</a>
                @endif
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <x-ui::flash />

    <x-ui::table :table="$table" />
</div>
