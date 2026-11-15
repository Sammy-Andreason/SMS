{{-- A Fees setup list ($tab, $table, $addUrl, $addLabel, $intro): the kit's setup list with the Fees tabs. --}}
<x-ui::setup-list :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.setup.title')" :subtitle="__($intro)" :table="$table" :add-url="$addUrl" :add-label="__($addLabel)">
    <x-slot:tabs><x-fees::setup.tabs :current="$tab" :fees-on="true" /></x-slot:tabs>
</x-ui::setup-list>
