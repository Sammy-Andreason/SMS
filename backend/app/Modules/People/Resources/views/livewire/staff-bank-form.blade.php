{{-- A staff member's salary account from a date (P3). The stored number is never shown or kept here. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.staff.title')" :title="$heading" :subtitle="__('people.staff.bank.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.staff.back_to_record') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('ui.form.save')">
            <x-ui::field.select name="bank" :label="__('people.staff.bank.bank')" :options="$banks" :placeholder="__('people.staff.bank.choose')" required />
            <x-ui::field.text name="accountNo" :label="__('people.staff.bank.account_no')" :hint="__('people.staff.bank.account_no_hint')" inputmode="numeric" autocomplete="off" required />
            <x-ui::field.date name="effectiveFrom" :label="__('people.staff.effective_from')" :hint="__('people.staff.effective_from_hint')" required />
        </x-ui::form>
    </div>
</div>
