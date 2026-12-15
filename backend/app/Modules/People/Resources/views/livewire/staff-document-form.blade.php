{{-- Adds a document to a staff member's record (P4): kind, title, an optional expiry and the file. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.staff.title')" :title="$heading" :subtitle="__('people.staff.document.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.staff.back_to_record') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('ui.form.save')">
            <x-ui::field.select name="kind" :label="__('people.staff.document.kind_label')" :options="$kinds" :placeholder="__('people.staff.document.choose')" required />
            <x-ui::field.text name="title" :label="__('people.staff.document.title_label')" maxlength="100" required />
            <x-ui::field.date name="expiresOn" :label="__('people.staff.document.expires_on')" :hint="__('people.staff.document.expires_on_hint')" />
            <x-ui::field.upload wire:model="file" :label="__('people.staff.document.file')" :hint="__('people.staff.document.file_hint')" accept="image/*,application/pdf" required />
        </x-ui::form>
    </div>
</div>
