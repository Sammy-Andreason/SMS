{{--
    The leave requests (Requests\Index): the Waiting and Decided tabs ($tabs, $tabLabels, the $current one) over the
    kit table ($table).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('leave.eyebrow')" :title="__('leave.requests.title')" :subtitle="__('leave.requests.intro')" />
    <x-ui::flash />

    <x-ui::tabs :tabs="$tabs" :labels="$tabLabels" :current="$current" :label="__('leave.requests.tabs_label')" />

    <x-ui::table :table="$table" />
</div>
