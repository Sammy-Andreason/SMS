{{--
    A screen that is a page header and one kit table: $title (translation key), $table (TableView), and optionally
    $eyebrow and $subtitle (translation keys), and $addUrl with $addLabel (an Add button; null $addUrl shows none).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="isset($eyebrow) ? __($eyebrow) : null" :title="__($title)" :subtitle="isset($subtitle) ? __($subtitle) : null">
        @if (($addUrl ?? null) !== null)
            <x-slot:actions>
                <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __($addLabel) }}</a>
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <x-ui::flash />

    <x-ui::table :table="$table" />
</div>
