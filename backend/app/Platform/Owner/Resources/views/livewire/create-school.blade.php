<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('owner.eyebrow')" :title="__('owner.school.add')" :subtitle="__('owner.school.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('owner.school.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('owner.school.add')">
            <x-ui::field.text name="name" :label="__('owner.school.name')" required />
            <x-ui::field.text name="slug" :label="__('owner.school.slug')" :hint="__('owner.school.slug_hint')" required />
            <x-ui::field.text name="timezone" :label="__('owner.school.timezone')" required />
            <x-ui::field.text name="adminName" :label="__('owner.school.admin_name')" required />
            <x-ui::field.email name="adminEmail" :label="__('owner.school.admin_email')" :hint="__('owner.school.admin_contact_hint')" />
            <x-ui::field.phone name="adminPhone" :label="__('owner.school.admin_phone')" :hint="__('people.staff.phone_hint')" />
        </x-ui::form>
    </div>
</div>
