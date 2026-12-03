{{--
    A Fees approvals list ($tab, $table): what waits for this user's decision, with a tab for each kind of document
    (concessions; cancellations and write-offs), both routed under the same approver's permission.
--}}
@php($school = app(\App\Platform\Tenancy\CurrentSchool::class)->require())
<x-ui::setup-list :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.approvals.title')" :subtitle="__('fees.approvals.intro')" :table="$table">
    <x-slot:tabs>
        <x-ui::tabs :tabs="['concessions', 'adjustments']" :current="$tab" :label="__('fees.approvals.tabs.label')"
            :labels="['concessions' => __('fees.approvals.tabs.concessions'), 'adjustments' => __('fees.approvals.tabs.adjustments')]"
            :urls="['concessions' => route('fees.approvals', ['school' => $school]), 'adjustments' => route('fees.approvals.adjustments', ['school' => $school])]" />
    </x-slot:tabs>
</x-ui::setup-list>
