{{--
    The general ledger (Livewire\GeneralLedger): the account and the range, then, for a control account with no party
    chosen, its parties' balances adding up to the account; then the lines a page at a time, the opening balance first
    and the closing balance last, each line's running balance in brackets when it is against the account's normal
    side, each line's journal number opening the journal.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.general.title')" :subtitle="$chosen === null ? __('ledger.general.subtitle') : $period">
        @if ($export !== null)
            <x-slot:actions>
                <x-ui::export-button :export="$export" />
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <div class="flex flex-wrap items-end gap-2">
        <label class="ui-label min-w-[260px] flex-1">
            {{ __('ledger.books.account') }}
            <select class="ui-input" wire:model.live="account">
                <option value="">{{ __('ledger.general.choose_account') }}</option>
                @foreach ($accounts as $id => $label)
                    <option value="{{ $id }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="ui-label">
            {{ __('ledger.reports.from') }}
            <input type="date" class="ui-input" wire:model.live.debounce.500ms="from">
        </label>
        <label class="ui-label">
            {{ __('ledger.reports.to') }}
            <input type="date" class="ui-input" wire:model.live.debounce.500ms="to">
        </label>
        @if ($party !== '')
            <button type="button" class="ui-btn" wire:click="$set('party', '')">{{ __('ledger.general.all_parties') }}</button>
        @endif
    </div>

    @if ($party !== '')
        <p class="ui-note m-0" role="status">{{ __('ledger.general.showing_party', ['party' => $partyNames[$party] ?? $party]) }}</p>
    @endif

    @if ($chosen === null)
        <x-ui::empty-state :title="__('ledger.general.choose_account')" />
    @else
        @if ($parties !== null)
            <section class="flex flex-col gap-2" aria-labelledby="by-party">
                <h2 id="by-party" class="text-base font-semibold">{{ __('ledger.general.by_party') }}</h2>
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('ledger.general.party') }}</th>
                                <th scope="col" class="text-right">{{ __('ledger.general.balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($parties as $partyId => $balance)
                                <tr wire:key="party-{{ $partyId }}">
                                    <td>
                                        <button type="button" class="hover:underline" wire:click="$set('party', @js($partyId))">{{ $partyNames[$partyId] ?? $partyId }}</button>
                                    </td>
                                    <td class="text-right tabular-nums">{{ \App\Modules\Ledger\Support\LedgerText::balance($balance) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="font-semibold">
                                <td>{{ __('ledger.general.parties_total') }}</td>
                                <td class="text-right tabular-nums">{{ \App\Modules\Ledger\Support\LedgerText::balance($partiesTotal) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        @endif

        <div class="ui-table-wrap">
            <table class="ui-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('ledger.general.date') }}</th>
                        <th scope="col">{{ __('ledger.general.journal') }}</th>
                        <th scope="col">{{ __('ledger.general.description') }}</th>
                        @if ($control)
                            <th scope="col">{{ __('ledger.general.party') }}</th>
                        @endif
                        <th scope="col" class="text-right">{{ __('ledger.trial.debit') }}</th>
                        <th scope="col" class="text-right">{{ __('ledger.trial.credit') }}</th>
                        <th scope="col" class="text-right">{{ __('ledger.general.balance') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $index => $row)
                        @php($journalId = $row['journal_id'] ?? null)
                        <tr wire:key="ledger-row-{{ $page }}-{{ $index }}" @class(['font-semibold' => $journalId === null])>
                            <td>{{ $row['entry_date'] ?? '' }}</td>
                            <td>
                                @if ($journalId !== null && $drills)
                                    <a href="{{ route('ledger.journals.show', ['school' => $school, 'journal' => $journalId]) }}" class="hover:underline">{{ $row['journal_no'] }}</a>
                                @else
                                    {{ $row['journal_no'] ?? '' }}
                                @endif
                            </td>
                            <td>{{ $row['description'] ?? '' }}</td>
                            @if ($control)
                                <td>{{ $row['party'] ?? '' }}</td>
                            @endif
                            <td class="text-right tabular-nums">{{ isset($row['debit']) && ! $row['debit']->isZero() ? $row['debit']->format() : '' }}</td>
                            <td class="text-right tabular-nums">{{ isset($row['credit']) && ! $row['credit']->isZero() ? $row['credit']->format() : '' }}</td>
                            <td class="text-right tabular-nums">{{ isset($row['balance']) ? \App\Modules\Ledger\Support\LedgerText::balance($row['balance']) : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($page > 1 || $more)
            <div class="flex gap-2">
                @if ($page > 1)
                    <button type="button" class="ui-btn ui-btn-sm" wire:click="previousPage">{{ __('ui.table.previous') }}</button>
                @endif
                @if ($more)
                    <button type="button" class="ui-btn ui-btn-sm" wire:click="nextPage">{{ __('ui.table.next') }}</button>
                @endif
            </div>
        @endif
    @endif
</div>
