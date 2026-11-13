<x-school::setup.form-page tab="subjects" :title="$title" :back-url="$backUrl">
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('school.setup.subjects.add') : __('ui.form.save')">
        <x-ui::field.text name="name" :label="__('school.setup.subjects.name')" required />
        <x-ui::field.text name="code" :label="__('school.setup.subjects.code')" :hint="__('school.setup.subjects.code_hint')" />
    </x-ui::form>
</x-school::setup.form-page>
