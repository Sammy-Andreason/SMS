{{--
    The chart of accounts: the tabs (accounts, mappings), Add account and Add bank account, then the tree by code,
    each account indented under its group, with its type, whether it takes entries, its money kind and its balance
    today; an archived account struck through, with Restore in place of Archive. The confirm dialogs below.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.accounts.title')" :subtitle="__('ledger.accounts.subtitle')">
        <x-slot:actions>
            <button type="button" class="ui-btn" wire:click="askAddBank">{{ __('ledger.accounts.add_bank') }}</button>
            <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __('ledger.accounts.add') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <x-ui::tabs :tabs="['accounts', 'mappings']" :labels="['accounts' => __('ledger.accounts.tab'), 'mappings' => __('ledger.mappings.tab')]" current="accounts" :label="__('ledger.accounts.tabs_label')" :urls="$tabUrls" />

    <x-ui::flash />

    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($rows === [])
        <x-ui::empty-state :title="__('ledger.accounts.empty')" />
    @else
        <div class="ui-table-wrap">
            <table class="ui-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('ledger.books.code') }}</th>
                        <th scope="col">{{ __('ledger.books.account') }}</th>
                        <th scope="col">{{ __('ledger.books.type') }}</th>
                        <th scope="col">{{ __('ledger.accounts.takes_entries') }}</th>
                        <th scope="col">{{ __('ledger.accounts.money_kind') }}</th>
                        <th scope="col" class="text-right">{{ __('ledger.accounts.balance') }}</th>
                        <th scope="col" class="text-right"><span class="sr-only">{{ __('ui.table.actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php($account = $row['account'])
                        @php($archived = $account->archived_at !== null)
                        <tr wire:key="account-{{ $account->id }}" @class(['text-muted line-through' => $archived])>
                            <td class="tabular-nums">{{ $account->code }}</td>
                            <td>
                                <span style="padding-left: {{ $row['depth'] * 1.25 }}rem" @class(['font-semibold' => ! $account->is_postable])>
                                    <a href="{{ route('ledger.accounts.edit', ['school' => $school, 'account' => $account]) }}" class="hover:underline">{{ $account->name }}</a>
                                </span>
                                @if ($archived)
                                    <span class="ui-pill ui-pill-mute">{{ __('ledger.accounts.archived_pill') }}</span>
                                @endif
                            </td>
                            <td>{{ $row['type'] }}</td>
                            <td>{{ $account->is_postable ? __('ledger.accounts.postable') : __('ledger.accounts.group') }}</td>
                            <td>{{ $row['money'] }}</td>
                            <td class="text-right tabular-nums">{{ $row['balance']->format() }}</td>
                            <td class="text-right">
                                @if ($archived)
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="askRestore(@js($account->id))"
                                        aria-label="{{ __('ledger.accounts.restore_row', ['account' => $account->code.' '.$account->name]) }}">{{ __('ledger.accounts.restore') }}</button>
                                @else
                                    <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askArchive(@js($account->id))"
                                        aria-label="{{ __('ledger.accounts.archive_row', ['account' => $account->code.' '.$account->name]) }}">{{ __('ledger.accounts.archive') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($asking === 'archive')
        <x-ui::confirm-dialog :message="__('ledger.accounts.archive_confirm', ['account' => $askedLabel])" confirm="archive" cancel="stopAsking"
            :danger="true" :confirm-label="__('ledger.accounts.archive')" />
    @elseif ($asking === 'restore')
        <x-ui::confirm-dialog :message="__('ledger.accounts.restore_confirm', ['account' => $askedLabel])" confirm="restore" cancel="stopAsking"
            :confirm-label="__('ledger.accounts.restore')" />
    @elseif ($asking === 'add_bank')
        <x-ui::confirm-dialog :message="__('ledger.accounts.add_bank_confirm')" confirm="addBank" cancel="stopAsking" :confirm-label="__('ledger.accounts.add_bank')">
            <x-ui::field.text name="bankName" :label="__('ledger.books.bank_name')" :hint="__('ledger.books.bank_name_hint')" required />
        </x-ui::confirm-dialog>
    @endif
</div>
