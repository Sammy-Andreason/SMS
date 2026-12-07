{{--
    The books' entries on the Reconcile screen ($rows): a tick when something is left of it and the viewer may
    reconcile, the day, the journal number, what it says with its source link, money in or out, and what is left to
    match. $empty when there are none ('' for none shown).
--}}
@if ($rows === [])
    @if ($empty !== '')
        <x-ui::empty-state :title="$empty" />
    @endif
@else
    <div class="ui-table-wrap">
        <table class="ui-table">
            <thead>
                <tr>
                    @if ($mayReconcile)
                        <th scope="col"><span class="sr-only">{{ __('banking.reconcile.pick') }}</span></th>
                    @endif
                    <th scope="col">{{ __('banking.reconcile.entry_date') }}</th>
                    <th scope="col">{{ __('banking.reconcile.entry_journal') }}</th>
                    <th scope="col">{{ __('banking.reconcile.entry_description') }}</th>
                    <th scope="col" class="text-right">{{ __('banking.line.in') }}</th>
                    <th scope="col" class="text-right">{{ __('banking.line.out') }}</th>
                    <th scope="col" class="text-right">{{ __('banking.reconcile.entry_left') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr wire:key="entry-{{ $row['id'] }}">
                        @if ($mayReconcile)
                            <td>
                                @if ($row['pickable'])
                                    <input type="checkbox" class="size-4 accent-accent" aria-label="{{ __('banking.reconcile.pick_entry', ['journal' => $row['journal']]) }}" wire:model="entryPicks.{{ $row['id'] }}" x-on:change="$wire.pickTotals().then(totals => $dispatch('reconcile-picked', totals))">
                                @endif
                            </td>
                        @endif
                        <td class="tabular-nums">{{ $row['date'] }}</td>
                        <td>{{ $row['journal'] }}</td>
                        <td>
                            {{ $row['description'] }}
                            @if ($row['link'] !== null)
                                <a href="{{ $row['link']['url'] }}" class="underline">{{ $row['link']['label'] }}</a>
                            @endif
                        </td>
                        <td class="text-right tabular-nums">{{ $row['in'] }}</td>
                        <td class="text-right tabular-nums">{{ $row['out'] }}</td>
                        <td class="text-right tabular-nums">{{ $row['available'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
