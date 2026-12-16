{{--
    The releases of security deposits (Livewire\Refunds\DepositReleases, pilot plan B2.6): a kit table of every
    release. For the accountant it is the Deposit releases tab of Refunds and write-offs ($tabs); the principal opens it
    from the approvals screen, with no tabs. The Mark paid dialog ($asked: the release it is open for) takes the method,
    the accounts that method takes, the reference and the day; Void is the kit's row-action dialog.
--}}
@php($school = app(\App\Platform\Tenancy\CurrentSchool::class)->require())
<div class="flex flex-col gap-5">
    <x-ui::setup-list :eyebrow="__('fees.refunds.eyebrow')" :title="__('fees.refunds.deposits')" :subtitle="__('fees.refunds.deposit.intro')" :table="$table">
        @if ($tabs)
            <x-slot:tabs>
                <x-ui::tabs :tabs="['refunds', 'write_offs', 'deposits']" current="deposits" :label="__('fees.refunds.tabs.label')"
                    :labels="['refunds' => __('fees.refunds.refunds'), 'write_offs' => __('fees.refunds.write_offs'), 'deposits' => __('fees.refunds.deposits')]"
                    :urls="['refunds' => route('fees.refunds', ['school' => $school]), 'write_offs' => route('fees.refunds.write-offs', ['school' => $school]), 'deposits' => route('fees.refunds.deposits', ['school' => $school])]" />
            </x-slot:tabs>
        @endif
    </x-ui::setup-list>

    @if ($asking === 'pay' && $asked !== null)
        <x-ui::confirm-dialog :message="__('fees.refunds.deposit.pay_confirm', ['amount' => $asked['amount'], 'student' => $asked['student']])" :warning="__('fees.refunds.deposit.pay_warning')"
            confirm="confirmPay" cancel="stopAsking" :confirm-label="__('fees.refunds.pay_confirm_label')">
            <x-ui::field.select name="payMethod" :label="__('fees.refunds.method')" :options="$methodOptions" :placeholder="false" live required />
            <x-ui::field.select name="payAccount" :label="__('fees.refunds.account')" :options="$accountOptions" :placeholder="false" required />
            @if ($needsReference)
                <x-ui::field.input name="payReference" :label="__('fees.refunds.reference')" :hint="__('fees.refunds.reference_hint')" required />
            @endif
            <x-ui::field.date name="payOn" :label="__('fees.refunds.paid_on')" required />
        </x-ui::confirm-dialog>
    @endif
</div>
