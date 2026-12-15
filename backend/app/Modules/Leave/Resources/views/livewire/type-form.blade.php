{{-- A leave type and its policy for this leave year or the next (Types\Form). --}}
<x-ui::form-page :eyebrow="__('leave.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('leave.types.back')">
    @if ($thisYearOpened)
        <p class="ui-note m-0">{{ __('leave.policy.this_year_opened') }}</p>
    @endif
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('leave.types.add') : __('ui.form.save')">
        <x-ui::field.text name="name" :label="__('leave.types.name')" maxlength="60" required />
        <x-ui::field.select name="counting" :label="__('leave.types.counting')" :options="$countingOptions" :placeholder="false" required />
        <x-ui::field.toggle name="isPaid" :label="__('leave.types.paid')" full />
        <x-ui::field.select name="effectiveYear" :label="__('leave.policy.effective_year')" :hint="__('leave.policy.effective_year_hint')"
            :options="$yearOptions" :placeholder="false" live required />
        <x-ui::field.text name="yearlyDays" :label="__('leave.policy.yearly_days')" :hint="__('leave.policy.yearly_days_hint')" inputmode="decimal" required />
        <x-ui::field.toggle name="carriesForward" :label="__('leave.policy.carries_forward')" full />
        <x-ui::field.text name="carryForwardCap" :label="__('leave.policy.carry_forward_cap')" :hint="__('leave.policy.carry_forward_cap_hint')" inputmode="decimal" />
    </x-ui::form>
</x-ui::form-page>
