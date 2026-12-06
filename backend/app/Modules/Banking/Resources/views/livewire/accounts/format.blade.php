{{--
    A bank's statement format (Accounts\Format): the column map, saved; and "Try it on a file", which reads a statement
    with the map as it stands and shows $tried (its first lines and balances, or why it cannot be read).
--}}
<x-ui::form-page :eyebrow="__('banking.eyebrow')" :title="__('banking.format.title', ['name' => $ledgerName])" :back-url="$backUrl" :back-label="__('banking.format.back')">
    <p class="ui-note m-0 mb-4">{{ __('banking.format.intro') }}</p>
    <x-ui::form submit="save" :submit-label="__('ui.form.save')">
        <x-ui::field.text name="headerRow" :label="__('banking.format.header_row')" :hint="__('banking.format.header_row_hint')" inputmode="numeric" required />
        <x-ui::field.select name="delimiter" :label="__('banking.format.delimiter')" :options="$delimiters" :placeholder="false" :hint="__('banking.format.delimiter_hint')" />
        <x-ui::field.text name="date" :label="__('banking.format.date')" :hint="__('banking.format.column_hint')" maxlength="100" required />
        <x-ui::field.select name="dateFormat" :label="__('banking.format.date_format')" :options="$dateFormats" :placeholder="false" :hint="__('banking.format.date_format_hint')" />
        <x-ui::field.text name="description" :label="__('banking.format.description')" maxlength="100" required />
        <x-ui::field.text name="reference" :label="__('banking.format.reference')" :hint="__('banking.format.optional')" maxlength="100" />
        <x-ui::field.text name="moneyIn" :label="__('banking.format.money_in')" :hint="__('banking.format.two_columns_hint')" maxlength="100" />
        <x-ui::field.text name="moneyOut" :label="__('banking.format.money_out')" maxlength="100" />
        <x-ui::field.text name="amount" :label="__('banking.format.amount')" :hint="__('banking.format.amount_hint')" maxlength="100" />
        <x-ui::field.text name="balance" :label="__('banking.format.balance')" :hint="__('banking.format.optional')" maxlength="100" />
        <x-ui::field.text name="openingRow" :label="__('banking.format.opening_row')" :hint="__('banking.format.cell_hint')" inputmode="numeric" />
        <x-ui::field.text name="openingCol" :label="__('banking.format.opening_col')" maxlength="3" />
        <x-ui::field.text name="closingRow" :label="__('banking.format.closing_row')" inputmode="numeric" />
        <x-ui::field.text name="closingCol" :label="__('banking.format.closing_col')" maxlength="3" />
        <x-ui::field.toggle name="crDr" :label="__('banking.format.cr_dr')" />
    </x-ui::form>

    <div class="mt-6 flex flex-col gap-3 border-t border-line pt-4">
        <h2 class="m-0 text-base font-semibold">{{ __('banking.format.try_title') }}</h2>
        <p class="ui-note m-0">{{ __('banking.format.try_intro') }}</p>
        <form wire:submit="tryFile" class="flex flex-col gap-3" novalidate>
            <x-ui::field.upload wire:model="file" :label="__('banking.statement.file')" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" />
            <div><button type="submit" class="ui-btn" wire:loading.attr="disabled" wire:target="tryFile,file">{{ __('banking.format.try') }}</button></div>
        </form>
        @if ($tried !== null)
            @if ($tried['refused'] !== null)
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $tried['refused'] }}</p>
            @else
                <p class="ui-note ui-note-good m-0" role="status">{{ trans_choice('banking.format.try_read', $tried['count'], ['count' => $tried['count']]) }}</p>
                @if ($tried['opening'] !== null)
                    <p class="m-0">{{ __('banking.statement.opening') }}: {{ $tried['opening'] }}. {{ __('banking.statement.closing') }}: {{ $tried['closing'] }}.</p>
                @endif
                <x-ui::report-table :columns="$columns" :rows="$tried['rows']" :page="1" />
            @endif
        @endif
    </div>
</x-ui::form-page>
