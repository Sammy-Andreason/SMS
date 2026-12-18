{{-- A staff member's position from a date (P3): a change dated a day that has one replaces it. --}}
<x-ui::form-page :eyebrow="__('people.staff.title')" :title="$heading" :subtitle="__('people.staff.position.intro')" :back-url="$backUrl" :back-label="__('people.staff.back_to_record')">
    <x-ui::form submit="save" :submit-label="__('ui.form.save')">
        <x-ui::field.text name="title" :label="__('people.staff.position.title_label')" maxlength="100" required />
        <x-ui::field.text name="department" :label="__('people.staff.position.department')" maxlength="100" />
        <x-ui::field.date name="effectiveFrom" :label="__('people.staff.effective_from')" :hint="__('people.staff.effective_from_hint')" required />
    </x-ui::form>
</x-ui::form-page>
