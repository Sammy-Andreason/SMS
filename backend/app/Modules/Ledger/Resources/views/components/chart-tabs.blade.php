@props(['current'])
{{-- The chart of accounts' tabs: the accounts and the mappings, each a link in the current school. --}}
@php($school = app(\App\Platform\Tenancy\CurrentSchool::class)->require())
<x-ui::tabs :tabs="['accounts', 'mappings']" :current="$current" :label="__('ledger.accounts.tabs_label')"
    :labels="['accounts' => __('ledger.accounts.tab'), 'mappings' => __('ledger.mappings.tab')]"
    :urls="['accounts' => route('ledger.accounts', ['school' => $school]), 'mappings' => route('ledger.mappings', ['school' => $school])]" />
