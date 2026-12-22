{{--
    The Mark paid dialog of the refunds and deposit releases tabs (Livewire\Refunds\Concerns\MarksPaid): $message and
    $warning are the screen's own wording; the method, the accounts that method takes ($accountOptions), the
    reference while the method needs one ($needsReference) and the day.
--}}
<x-ui::confirm-dialog :message="$message" :warning="$warning"
    confirm="confirmPay" cancel="stopAsking" :confirm-label="__('fees.refunds.pay_confirm_label')">
    <x-ui::field.select name="payMethod" :label="__('fees.refunds.method')" :options="$methodOptions" :placeholder="false" live required />
    <x-ui::field.select name="payAccount" :label="__('fees.refunds.account')" :options="$accountOptions" :placeholder="false" required />
    @if ($needsReference)
        <x-ui::field.input name="payReference" :label="__('fees.refunds.reference')" :hint="__('fees.refunds.reference_hint')" required />
    @endif
    <x-ui::field.date name="payOn" :label="__('fees.refunds.paid_on')" required />
</x-ui::confirm-dialog>
