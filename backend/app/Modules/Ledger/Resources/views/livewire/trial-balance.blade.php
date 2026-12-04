{{--
    The trial balance (Livewire\TrialBalance): as of a date or for a period, then each account on the side it stands,
    its name opening its general ledger over the same range, then the totals and "Balanced" or the difference.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.trial.title')" :subtitle="$period">
        @if ($export !== null)
            <x-slot:actions>
                <x-ui::export-button :export="$export" />
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <div class="flex flex-wrap items-end gap-2">
        <label class="ui-label">
            {{ __('ledger.trial.mode') }}
            <select class="ui-input" wire:model.live="mode">
                <option value="as_of">{{ __('ledger.trial.mode_as_of') }}</option>
                <option value="period">{{ __('ledger.trial.mode_period') }}</option>
            </select>
        </label>
        @if ($mode === 'period')
            <label class="ui-label">
                {{ __('ledger.reports.from') }}
                <input type="date" class="ui-input" wire:model.live.debounce.500ms="from">
            </label>
        @endif
        <label class="ui-label">
            {{ $mode === 'period' ? __('ledger.reports.to') : __('ledger.trial.as_of_date') }}
            <input type="date" class="ui-input" wire:model.live.debounce.500ms="to">
        </label>
    </div>

    @if ($mode === 'period')
        <p class="ui-note m-0">{{ __('ledger.trial.period_note') }}</p>
    @endif

    @if ($rows === [])
        <x-ui::empty-state :title="__('ledger.trial.empty')" />
    @else
        <div class="ui-table-wrap">
            <table class="ui-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('ledger.books.code') }}</th>
                        <th scope="col">{{ __('ledger.books.account') }}</th>
                        <th scope="col">{{ __('ledger.books.type') }}</th>
                        <th scope="col" class="text-right">{{ __('ledger.trial.debit') }}</th>
                        <th scope="col" class="text-right">{{ __('ledger.trial.credit') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="trial-{{ $row['account_id'] }}">
                            <td class="tabular-nums">{{ $row['code'] }}</td>
                            <td>
                                <a href="{{ route('ledger.general', ['school' => $school, 'account' => $row['account_id'], 'from' => $from, 'to' => $to]) }}" class="hover:underline">{{ $row['name'] }}</a>
                            </td>
                            <td>{{ $row['type'] }}</td>
                            <td class="text-right tabular-nums">{{ $row['debit']->isZero() ? '' : $row['debit']->format() }}</td>
                            <td class="text-right tabular-nums">{{ $row['credit']->isZero() ? '' : $row['credit']->format() }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="font-semibold">
                        <td></td>
                        <td>{{ __('ledger.trial.total') }}</td>
                        <td></td>
                        <td class="text-right tabular-nums">{{ $totals['debit']->format() }}</td>
                        <td class="text-right tabular-nums">{{ $totals['credit']->format() }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif

    @if ($difference->isZero())
        <p class="ui-note ui-note-good m-0" role="status">{{ __('ledger.trial.balanced') }}</p>
    @else
        <p class="ui-note ui-note-bad m-0" role="alert">{{ __('ledger.trial.difference', ['amount' => $difference->format()]) }}</p>
    @endif
</div>
