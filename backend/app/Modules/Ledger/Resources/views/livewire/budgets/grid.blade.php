{{--
    The budget grid (Budgets\Form): each income and expense account by code, its Year figure and its months, and its
    total; the columns' totals and the budget's in the foot. Inputs while $editable (sent as typed, so the totals follow), else the figures
    as saved. A figure refused shows under its cell.
--}}
<div class="ui-table-wrap">
    <table class="ui-table">
        <caption class="sr-only">{{ __('ledger.budget.grid') }}</caption>
        <thead>
            <tr>
                <th scope="col">{{ __('ledger.books.account') }}</th>
                @foreach ($columns as $key => $label)
                    <th scope="col" class="text-right">{{ $label }}</th>
                @endforeach
                <th scope="col" class="text-right">{{ __('ledger.budget.column.total') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($accounts as $account)
                <tr wire:key="budget-{{ $account->id }}">
                    <th scope="row" class="min-w-[220px] text-left font-normal">{{ $account->label() }}</th>
                    @foreach ($columns as $key => $label)
                        <td class="min-w-[96px]">
                            @if ($editable)
                                <input type="text" class="ui-input text-right tabular-nums" inputmode="decimal" autocomplete="off"
                                    aria-label="{{ __('ledger.budget.cell', ['account' => $account->label(), 'column' => $label]) }}"
                                    wire:model.live.debounce.500ms="cells.{{ $account->id }}.{{ $key }}"
                                    @error('cells.'.$account->id.'.'.$key) aria-invalid="true" @enderror>
                                @error('cells.'.$account->id.'.'.$key)
                                    <span class="ui-error" role="alert">{{ $message }}</span>
                                @enderror
                            @else
                                <span class="block text-right tabular-nums">{{ $cells[$account->id][$key] ?? '' }}</span>
                            @endif
                        </td>
                    @endforeach
                    <td class="text-right tabular-nums">{{ $totals['rows'][$account->id] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="font-semibold" aria-live="polite">
                <th scope="row" class="text-left">{{ __('ledger.budget.column.total') }}</th>
                @foreach ($columns as $key => $label)
                    <td class="text-right tabular-nums">{{ $totals['columns'][$key] ?? '' }}</td>
                @endforeach
                <td class="text-right tabular-nums">{{ $totals['all'] }}</td>
            </tr>
        </tfoot>
    </table>
    @if ($totals['unreadable'] ?? false)
        <p class="ui-note ui-note-warn m-0" role="status">{{ __('ui.money.totals_leave_out') }}</p>
    @endif
</div>
