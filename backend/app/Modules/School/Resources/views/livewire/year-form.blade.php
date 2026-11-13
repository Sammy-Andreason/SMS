<x-school::setup.form-page tab="years" :title="$title" :back-url="$backUrl">
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('school.setup.years.add') : __('ui.form.save')">
        <x-ui::field.text name="name" :label="__('school.setup.years.name')" :hint="__('school.setup.years.name_hint')" required full />
        <x-ui::field.date name="startsOn" :label="__('school.setup.years.starts_on')" required />
        <x-ui::field.date name="endsOn" :label="__('school.setup.years.ends_on')" required />
    </x-ui::form>
</x-school::setup.form-page>
