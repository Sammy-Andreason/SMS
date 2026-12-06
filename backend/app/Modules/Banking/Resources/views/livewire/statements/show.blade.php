{{-- One imported statement (Statements\Show): its details, Open the file, and its new lines a page at a time. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('banking.eyebrow')" :title="$bank" :subtitle="$period">
        <x-slot:actions>
            <button type="button" class="ui-btn" wire:click="openStatementFile">{{ __('banking.statement.open_file') }}</button>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('banking.statements.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    <dl class="m-0 grid gap-x-4 gap-y-1 md:grid-cols-[max-content_1fr]">
        <dt class="text-muted">{{ __('banking.statement.opening') }}</dt><dd class="m-0">{{ $opening }}</dd>
        <dt class="text-muted">{{ __('banking.statement.closing') }}</dt><dd class="m-0">{{ $closing }}</dd>
        <dt class="text-muted">{{ __('banking.statement.imported_by') }}</dt><dd class="m-0">{{ __('banking.statement.imported_by_on', ['name' => $importedBy, 'date' => $importedOn]) }}</dd>
    </dl>
    <p class="m-0" role="status">{{ $counts }}</p>

    @if ($rows === [])
        <x-ui::empty-state :title="__('banking.statement.no_new_lines')" />
    @else
        <x-ui::report-table :columns="$columns" :rows="$rows" :page="$page" />
    @endif

    <x-ui::report-pager :page="$page" :more="$more" />
</div>
