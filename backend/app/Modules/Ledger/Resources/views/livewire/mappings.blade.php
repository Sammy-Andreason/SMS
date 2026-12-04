{{--
    The mapping keys: each in words, the account it posts to, and Change (a picker of the accounts it may use, with
    Save and Cancel in place); a key whose account has entries shows as fixed.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.mappings.title')" :subtitle="__('ledger.mappings.subtitle')" />
    <x-ui::tabs :tabs="['accounts', 'mappings']" :labels="['accounts' => __('ledger.accounts.tab'), 'mappings' => __('ledger.mappings.tab')]" current="mappings" :label="__('ledger.accounts.tabs_label')" :urls="$tabUrls" />

    <x-ui::flash />

    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    <div class="ui-table-wrap">
        <table class="ui-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('ledger.mappings.key') }}</th>
                    <th scope="col">{{ __('ledger.books.account') }}</th>
                    <th scope="col" class="text-right"><span class="sr-only">{{ __('ui.table.actions') }}</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $key => $row)
                    <tr wire:key="mapping-{{ $key }}">
                        <td>{{ $row['label'] }}</td>
                        @if ($changing === $key)
                            <td colspan="2">
                                <form wire:submit="save" class="flex flex-wrap items-end gap-2" novalidate>
                                    <x-ui::field.select name="account" :label="__('ledger.books.account')" :options="$options" required />
                                    <button type="submit" class="ui-btn ui-btn-primary">{{ __('ui.form.save') }}</button>
                                    <button type="button" class="ui-btn" wire:click="cancel">{{ __('ui.confirm.cancel') }}</button>
                                </form>
                            </td>
                        @else
                            <td>{{ $row['account'] ?? __('ledger.mappings.none') }}</td>
                            <td class="text-right">
                                @if ($row['fixed'])
                                    <span class="ui-pill ui-pill-mute">{{ __('ledger.mappings.fixed') }}</span>
                                @else
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="change(@js($key))"
                                        aria-label="{{ __('ledger.mappings.change_row', ['key' => $row['label']]) }}">{{ __('ledger.mappings.change') }}</button>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
