{{-- School profile: the short name and the postal address, saved through SaveSetting. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('settings.eyebrow')" :title="__('settings.school.title')" :subtitle="__('settings.school.subtitle')" />

    <x-ui::tabs :tabs="$tabs['tabs']" :labels="$tabs['labels']" :urls="$tabs['urls']" current="school" :label="__('settings.tabs.label')" />

    <x-ui::flash />

    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('settings.school.save')">
            <x-ui::field.text name="shortName" :label="__('settings.school.short_name')" :hint="__('settings.school.short_name_hint')" maxlength="20" required />
            <x-ui::field.textarea name="addressLines" :label="__('settings.school.address')" :hint="__('settings.school.address_hint')" rows="4" />
        </x-ui::form>
    </div>
</div>
