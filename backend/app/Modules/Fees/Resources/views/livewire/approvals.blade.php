{{--
    A Fees approvals list ($tab, $table): what waits for this user's decision, with a tab for each kind of document
    (concessions; cancellations and write-offs; refunds; deposit releases), all routed under the same approver's permissions.
    The deposit releases tab links to every release with its status (fees.approvals.deposits.all).
--}}
@php($school = app(\App\Platform\Tenancy\CurrentSchool::class)->require())
<div class="flex flex-col gap-3">
<x-ui::setup-list :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.approvals.title')" :subtitle="__('fees.approvals.intro')" :table="$table">
    <x-slot:tabs>
        <x-ui::tabs :tabs="['concessions', 'adjustments', 'refunds', 'deposits']" :current="$tab" :label="__('fees.approvals.tabs.label')"
            :labels="['concessions' => __('fees.approvals.tabs.concessions'), 'adjustments' => __('fees.approvals.tabs.adjustments'), 'refunds' => __('fees.approvals.tabs.refunds'), 'deposits' => __('fees.approvals.tabs.deposits')]"
            :urls="['concessions' => route('fees.approvals', ['school' => $school]), 'adjustments' => route('fees.approvals.adjustments', ['school' => $school]), 'refunds' => route('fees.approvals.refunds', ['school' => $school]), 'deposits' => route('fees.approvals.deposits', ['school' => $school])]" />
    </x-slot:tabs>
</x-ui::setup-list>
@if ($tab === 'deposits')
    {{-- Every release with its status, where one decided or paid on an earlier day is voided (pilot plan B2.6). --}}
    <p class="m-0"><a href="{{ route('fees.approvals.deposits.all', ['school' => $school]) }}" class="font-semibold text-accent hover:underline">{{ __('fees.approvals.deposits_all') }}</a></p>
@endif
</div>
