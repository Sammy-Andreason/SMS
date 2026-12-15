{{-- A staff member's salary account from a date (P3). The stored number is never shown or kept here. A refusal
     on a record stronger than the actor is about the whole record, so it shows above the fields (P3-m2). --}}
<x-ui::form-page :eyebrow="__('people.staff.title')" :title="$heading" :subtitle="__('people.staff.bank.intro')" :back-url="$backUrl" :back-label="__('people.staff.back_to_record')">
    <x-ui::form submit="save" :submit-label="__('ui.form.save')" error-first>
        <x-ui::field.select name="bank" :label="__('people.staff.bank.bank')" :options="$banks" :placeholder="__('people.staff.bank.choose')" required />
        <x-ui::field.text name="accountNo" :label="__('people.staff.bank.account_no')" :hint="__('people.staff.bank.account_no_hint')" inputmode="numeric" autocomplete="off" required />
        <x-ui::field.date name="effectiveFrom" :label="__('people.staff.effective_from')" :hint="__('people.staff.effective_from_hint')" required />
    </x-ui::form>
</x-ui::form-page>
