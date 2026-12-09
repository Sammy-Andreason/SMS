{{--
    Import a bank statement (Statements\Import): the bank account ($accounts; $noFormat with $formatUrl when its format
    is not saved yet), the file, the two balances when its format reads none ($needsBalances, $signs), the statement's
    period (empty for the first and last line dates; Check fills it in), Check, and once
    checked the $preview (period, balances and whether they add up, n new and m already imported, new lines inside a
    period already imported with the tick that confirms them, a gap after the last statement, an opening balance that
    does not follow from the statements already imported, a start before the
    switch-over date, the first lines each new or already imported) with Import (refused on the page without a Check first).
--}}
<x-ui::form-page :eyebrow="__('banking.eyebrow')" :title="__('banking.statement.import_title')" :back-url="$backUrl" :back-label="__('banking.statements.back')">
    <p class="ui-note m-0 mb-4">{{ __('banking.statement.import_intro') }}</p>
    <x-ui::form submit="check" :submit-label="__('banking.statement.check')">
        <x-ui::field.select name="account" :label="__('banking.statement.account')" :options="$accounts" live required />
        <x-ui::field.upload wire:model="file" :label="__('banking.statement.file')" :hint="__('banking.statement.file_hint')" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required />
        @if ($noFormat)
            <p class="ui-note ui-note-warn m-0 md:col-span-2">
                {{ __('banking.statement.no_format') }}
                @if ($formatUrl !== null)
                    <a href="{{ $formatUrl }}" class="underline">{{ __('banking.format.open') }}</a>
                @endif
            </p>
        @endif
        @if ($needsBalances)
            <x-ui::field.money name="openingAmount" :label="__('banking.statement.opening')" required />
            <x-ui::field.select name="openingSign" :label="__('banking.statement.opening_sign')" :options="$signs" :placeholder="false" />
            <x-ui::field.money name="closingAmount" :label="__('banking.statement.closing')" required />
            <x-ui::field.select name="closingSign" :label="__('banking.statement.closing_sign')" :options="$signs" :placeholder="false" />
        @endif
        <x-ui::field.date name="periodFrom" :label="__('banking.statement.period_from')" :hint="__('banking.statement.period_from_hint')" />
        <x-ui::field.date name="periodTo" :label="__('banking.statement.period_to')" :hint="__('banking.statement.period_to_hint')" />
    </x-ui::form>

    @if ($preview !== null)
        <div class="mt-6 flex flex-col gap-3 border-t border-line pt-4">
            <h2 class="m-0 text-base font-semibold">{{ __('banking.statement.preview_title') }}</h2>
            <dl class="m-0 grid gap-x-4 gap-y-1 md:grid-cols-[max-content_1fr]">
                <dt class="text-muted">{{ __('banking.statement.period_label') }}</dt><dd class="m-0">{{ $preview['period'] }}</dd>
                <dt class="text-muted">{{ __('banking.statement.opening') }}</dt><dd class="m-0">{{ $preview['opening'] }}</dd>
                <dt class="text-muted">{{ __('banking.statement.closing') }}</dt><dd class="m-0">{{ $preview['closing'] }}</dd>
            </dl>
            @if ($preview['agrees'])
                <p class="ui-note ui-note-good m-0" role="status">{{ __('banking.statement.agrees') }}</p>
            @elseif ($preview['orderDisagrees'])
                <p class="ui-note ui-note-bad m-0" role="alert">{{ __('banking.statement.order_disagrees') }}</p>
            @elseif ($preview['mismatchRow'] !== null)
                <p class="ui-note ui-note-bad m-0" role="alert">{{ __('banking.statement.balance_mismatch_at', ['row' => $preview['mismatchRow']]) }}</p>
            @else
                <p class="ui-note ui-note-bad m-0" role="alert">{{ __('banking.statement.balance_mismatch') }}</p>
            @endif
            <p class="m-0" role="status">{{ __('banking.statement.counts', ['new' => $preview['new'], 'known' => $preview['known']]) }}</p>
            @if ($preview['gap'] !== null)
                <p class="ui-note ui-note-warn m-0">{{ __('banking.statement.gap', ['period' => $preview['gap']]) }}</p>
            @endif
            @if ($preview['overlap'] > 0)
                <div class="ui-note ui-note-warn m-0 flex flex-col gap-2" role="alert">
                    <p class="m-0">{{ trans_choice('banking.statement.overlap_warning', $preview['overlap'], ['count' => $preview['overlap']]) }}</p>
                    <x-ui::field.toggle name="overlapConfirmed" :label="__('banking.statement.overlap_confirm')" />
                </div>
            @endif
            @if ($preview['openingDiffers'] !== null)
                <p class="ui-note ui-note-warn m-0">{{ __('banking.statement.opening_differs', ['opening' => $preview['opening'], 'expected' => $preview['openingDiffers']]) }}</p>
            @endif
            @if ($preview['beforeSwitchOver'])
                <p class="ui-note ui-note-warn m-0">{{ __('banking.statement.before_switch_over') }}</p>
            @endif
            <x-ui::report-table :columns="$columns" :rows="$preview['rows']" :page="1" />
            @if ($preview['count'] > count($preview['rows']))
                <p class="text-muted m-0">{{ __('banking.statement.more_lines', ['shown' => count($preview['rows']), 'count' => $preview['count']]) }}</p>
            @endif
            @if ($preview['agrees'] && $preview['new'] === 0)
                {{-- Every line is already in: nothing to import, so no button (live test M13). --}}
                <p class="ui-note m-0" role="status">{{ __('banking.statement.nothing_new') }}</p>
            @elseif ($preview['agrees'])
                <div><button type="button" class="ui-btn ui-btn-primary" wire:click="importStatement" wire:loading.attr="disabled" wire:target="importStatement">{{ __('banking.statement.import') }}</button></div>
            @endif
        </div>
    @endif
</x-ui::form-page>
