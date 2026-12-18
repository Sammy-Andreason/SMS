<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.staff.title')" :title="$title">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.staff.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <div class="ui-panel">
        <p class="mt-0 mb-4 text-muted">{{ __('people.staff.form_intro') }}</p>
        <x-ui::form submit="save" :submit-label="$recordId === null ? __('people.staff.add') : __('ui.form.save')">
            <x-ui::field.text name="name" :label="__('people.staff.name')" required />
            <x-ui::field.text name="staffNo" :label="__('people.staff.staff_no')" />
            <x-ui::field.email name="email" :label="__('people.staff.email')" />
            <x-ui::field.phone name="phone" :label="__('people.staff.phone')" :hint="__('people.staff.phone_hint')" />
            @if ($showCid)
                <x-ui::field.text name="cid" :label="__('people.staff.cid')" autocomplete="off" />
            @endif
            <x-ui::field.select name="employmentType" :label="__('people.staff.employment_type_label')" :options="$employmentTypes" :placeholder="__('people.staff.employment_type_none')" />
            <x-ui::field.date name="joinedOn" :label="__('people.staff.joined_on')" :hint="__('people.staff.joined_on_hint')" />
            <x-ui::field.date name="contractEndsOn" :label="__('people.staff.contract_ends_on')" />
            <x-ui::field.date name="probationEndsOn" :label="__('people.staff.probation_ends_on')" />
            <x-ui::field.select name="worksDuringBreaks" :label="__('people.staff.works_during_breaks')" :options="$breakOptions" :hint="__('people.staff.works_during_breaks_hint')"
                :placeholder="$recordId === null ? __('people.staff.works_during_breaks_by_roles') : false" />
            <x-ui::field.textarea name="qualifications" :label="__('people.staff.qualifications')" :hint="__('people.staff.qualifications_hint')" class="resize-y" />
            <x-ui::field.checkboxes name="roles" :label="__('people.staff.roles')" :options="$roleOptions" />
        </x-ui::form>
    </div>

    @if ($confirmingOwnRole)
        <x-ui::confirm-dialog :message="__('people.staff.own_role_confirm')" :warning="__('people.staff.own_role_warning')"
            confirm="confirmSave" cancel="cancelSave" :confirm-label="__('people.staff.own_role_confirm_label')" danger />
    @endif

    @if ($confirmingNoRole)
        <x-ui::confirm-dialog :message="__('people.staff.no_role_confirm', ['name' => $name])" :warning="__('people.staff.no_role_warning')"
            confirm="confirmNoRole" cancel="cancelSave" :confirm-label="__('people.staff.no_role_confirm_label')" />
    @endif
</div>
