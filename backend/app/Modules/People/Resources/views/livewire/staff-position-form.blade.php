{{-- A staff member's position from a date (P3): a change dated a day that has one replaces it. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.staff.title')" :title="$heading" :subtitle="__('people.staff.position.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.staff.back_to_record') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('ui.form.save')">
            <x-ui::field.text name="title" :label="__('people.staff.position.title_label')" maxlength="100" required />
            <x-ui::field.text name="department" :label="__('people.staff.position.department')" maxlength="100" />
            <x-ui::field.date name="effectiveFrom" :label="__('people.staff.effective_from')" :hint="__('people.staff.effective_from_hint')" required />
        </x-ui::form>
    </div>
</div>
