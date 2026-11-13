{{-- A screen that is a page header and one kit table: $title (translation key), $table (TableView). --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :title="__($title)" :subtitle="isset($subtitle) ? __($subtitle) : null" />
    <x-ui::table :table="$table" />
</div>
