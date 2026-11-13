<x-school::setup.form-page tab="classes" :title="$title" :back-url="$backUrl">
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('school.setup.classes.add') : __('ui.form.save')">
        <x-ui::field.text name="name" :label="__('school.setup.classes.name')" :hint="__('school.setup.classes.name_hint')" required />
        <x-ui::field.text name="position" :label="__('school.setup.classes.position')" :hint="__('school.setup.classes.position_hint')" inputmode="numeric" required />
    </x-ui::form>
</x-school::setup.form-page>
