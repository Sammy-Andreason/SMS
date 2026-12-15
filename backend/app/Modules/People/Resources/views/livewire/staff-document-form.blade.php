{{-- Adds a document to a staff member's record (P4): kind, title, an optional expiry and the file. --}}
<x-ui::form-page :eyebrow="__('people.staff.title')" :title="$heading" :subtitle="__('people.staff.document.intro')" :back-url="$backUrl" :back-label="__('people.staff.back_to_record')">
    <x-ui::form submit="save" :submit-label="__('ui.form.save')">
        <x-ui::field.select name="kind" :label="__('people.staff.document.kind_label')" :options="$kinds" :placeholder="__('people.staff.document.choose')" required />
        <x-ui::field.text name="title" :label="__('people.staff.document.title_label')" maxlength="100" required />
        <x-ui::field.date name="expiresOn" :label="__('people.staff.document.expires_on')" :hint="__('people.staff.document.expires_on_hint')" />
        <x-ui::field.upload wire:model="file" :label="__('people.staff.document.file')" :hint="__('people.staff.document.file_hint')" accept="image/*,application/pdf" required />
    </x-ui::form>
</x-ui::form-page>
