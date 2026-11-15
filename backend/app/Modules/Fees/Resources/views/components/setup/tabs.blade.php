@props(['current'])
{{-- The Fees setup tabs: the start page, and once fees are on, the fee heads and the concession types. --}}
@php($school = app(\App\Platform\Tenancy\CurrentSchool::class)->require())
@php($tabs = app(\App\Platform\Settings\SchoolModules::class)->isOn('fees') ? ['start' => 'fees.start', 'heads' => 'fees.heads', 'types' => 'fees.concession-types'] : ['start' => 'fees.start'])
<x-ui::tabs :tabs="array_keys($tabs)" :current="$current" :label="__('fees.setup.tabs.label')"
    :labels="['start' => __('fees.setup.tabs.start'), 'heads' => __('fees.setup.tabs.heads'), 'types' => __('fees.setup.tabs.types')]"
    :urls="array_map(fn (string $route): string => route($route, ['school' => $school]), $tabs)" />
