<x-ui::form-page :eyebrow="__('fees.setup.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('fees.setup.back')">
    <x-slot:tabs><x-fees::setup.tabs current="types" :fees-on="true" /></x-slot:tabs>
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('fees.types.add') : __('ui.form.save')">
        <x-ui::field.text name="name" :label="__('fees.types.name')" required />
    </x-ui::form>
</x-ui::form-page>
