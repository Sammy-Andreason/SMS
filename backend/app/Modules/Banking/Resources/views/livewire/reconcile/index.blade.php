{{--
    The banks to reconcile (Reconcile\Index): each bank ($rows, its name linked to its Reconcile screen by $links) with
    its unmatched statement lines, proposals waiting, stale matches and last completed reconciliation.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('banking.eyebrow')" :title="__('banking.reconcile.index_title')" :subtitle="__('banking.reconcile.index_intro')" />

    <x-ui::flash />

    @if ($rows === [])
        <x-ui::empty-state :title="__('banking.reconcile.no_banks')" />
    @else
        <x-ui::report-table :columns="$columns" :rows="$rows" :page="1" :links="$links" />
    @endif
</div>
