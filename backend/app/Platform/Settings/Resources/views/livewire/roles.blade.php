{{-- Roles: the school's staff roles ($table), with the settings tabs ($tabs) and the add button ($addUrl). --}}
<x-ui::setup-list :eyebrow="__('settings.eyebrow')" :title="__('settings.roles.title')" :subtitle="__('settings.roles.subtitle')" :table="$table" :add-url="$addUrl" :add-label="__('settings.roles.add')">
    <x-slot:tabs>
        <x-ui::tabs :tabs="$tabs['tabs']" :labels="$tabs['labels']" :urls="$tabs['urls']" current="roles" :label="__('settings.tabs.label')" />
    </x-slot:tabs>
</x-ui::setup-list>
