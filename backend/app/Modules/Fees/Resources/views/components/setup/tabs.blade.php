@props(['current', 'feesOn'])
{{-- The Fees setup tabs: the start page, and once fees are on ($feesOn, from the screen), the heads, the schedule, the calendar and the concession types. --}}
@php($school = app(\App\Platform\Tenancy\CurrentSchool::class)->require())
@php($tabs = $feesOn ? ['start' => 'fees.start', 'heads' => 'fees.heads', 'schedule' => 'fees.schedule', 'calendar' => 'fees.calendar', 'types' => 'fees.concession-types'] : ['start' => 'fees.start'])
<x-ui::tabs :tabs="array_keys($tabs)" :current="$current" :label="__('fees.setup.tabs.label')"
    :labels="['start' => __('fees.setup.tabs.start'), 'heads' => __('fees.setup.tabs.heads'), 'schedule' => __('fees.setup.tabs.schedule'), 'calendar' => __('fees.setup.tabs.calendar'), 'types' => __('fees.setup.tabs.types')]"
    :urls="array_map(fn (string $route): string => route($route, ['school' => $school]), $tabs)" />
