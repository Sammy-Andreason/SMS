<x-fees::setup.form-page tab="types" :title="$title" :back-url="$backUrl">
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('fees.types.add') : __('ui.form.save')">
        <x-ui::field.text name="name" :label="__('fees.types.name')" required />
    </x-ui::form>
</x-fees::setup.form-page>
