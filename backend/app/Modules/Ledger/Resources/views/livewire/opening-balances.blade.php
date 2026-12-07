{{--
    The opening balances (OpeningBalances). The old books' closing trial balance: a grid of every postable account
    (code, account, debit, credit) with its totals and what they differ by; Save, Post and, while one is in force,
    Reverse the opening journal (with its confirm dialog and reason). Read only once the switch-over month is closed
    ($locked), and while the opening journal is in force ($readOnly: reverse, fix, post again). A row whose account no
    longer takes entries is marked. Below it the check: typed against the system per account, control accounts
    marked by where their figures come from, how many accounts differ, and what is left on Opening balance equity and
    which way.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.opening.title')" />
    <x-ui::flash />

    <p class="m-0 text-muted">{{ __('ledger.opening.intro', ['date' => $switchOver ?? '']) }}</p>
    <p class="m-0"><a href="{{ route('ledger.outstanding', ['school' => $school]) }}" class="underline">{{ __('ledger.opening.outstanding_link') }}</a></p>

    @if ($locked)
        <p class="ui-note ui-note-warn m-0" role="status">{{ __('ledger.opening.locked') }}</p>
    @elseif ($inForce !== null)
        <p class="ui-note m-0" role="status">{{ __('ledger.opening.posted_note') }}</p>
    @endif

    @if ($inForce !== null)
        <p class="ui-note ui-note-good m-0" role="status">
            <a href="{{ route('ledger.journals.show', ['school' => $school, 'journal' => $inForce['journal_id']]) }}" class="underline">{{ __('ledger.opening.in_force', ['journal' => $inForce['journal_no']]) }}</a>
        </p>
    @endif

    @if ($asking === 'reverse')
        <x-ui::confirm-dialog :message="__('ledger.opening.reverse_confirm', ['journal' => $inForce['journal_no'] ?? ''])" :warning="__('ledger.opening.reverse_warning')"
            reason danger confirm="confirmReverse" cancel="stopAsking" :confirm-label="__('ledger.opening.reverse')" />
    @endif

    <div class="ui-panel">
        <form wire:submit="save" class="flex flex-col gap-4" novalidate
            x-data x-on:ui-form-invalid.window="$nextTick(() => $el.querySelector('[aria-invalid=true]')?.focus())">
            <div class="ui-table-wrap">
                <table class="ui-table">
                    <caption class="sr-only">{{ __('ledger.opening.figures') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('ledger.books.code') }}</th>
                            <th scope="col">{{ __('ledger.books.account') }}</th>
                            <th scope="col" class="text-right">{{ __('ledger.trial.debit') }}</th>
                            <th scope="col" class="text-right">{{ __('ledger.trial.credit') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($accounts as $account)
                            <tr wire:key="figure-{{ $account->id }}">
                                <td class="tabular-nums">{{ $account->code }}</td>
                                <td>
                                    {{ $account->name }}
                                    @if ($account->is_control)
                                        <span class="ui-pill">{{ __('ledger.opening.control') }}</span>
                                    @endif
                                    @if (! $account->is_postable || $account->archived_at !== null)
                                        <span class="ui-pill ui-pill-bad">{{ __('ledger.opening.not_postable') }}</span>
                                    @endif
                                </td>
                                @foreach (['debit', 'credit'] as $side)
                                    <td>
                                        @if ($readOnly)
                                            <span class="block text-right tabular-nums">{{ $figures[$account->id][$side] ?? '' }}</span>
                                        @else
                                            <input type="text" class="ui-input text-right tabular-nums" inputmode="decimal" autocomplete="off"
                                                aria-label="{{ $side === 'debit' ? __('ledger.opening.figure_debit', ['account' => $account->label()]) : __('ledger.opening.figure_credit', ['account' => $account->label()]) }}" wire:model.blur="figures.{{ $account->id }}.{{ $side }}"
                                                @error('figures.'.$account->id.'.'.$side) aria-invalid="true" @enderror>
                                            @error('figures.'.$account->id.'.'.$side)
                                                <span class="ui-error" role="alert">{{ $message }}</span>
                                            @enderror
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="font-semibold">
                            <td colspan="2">{{ __('ledger.opening.totals') }}</td>
                            <td class="text-right tabular-nums">{{ $totals['debit'] }}</td>
                            <td class="text-right tabular-nums">{{ $totals['credit'] }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div aria-live="polite">
                @if ($totals['balanced'])
                    <span class="ui-pill ui-pill-good">{{ __('ledger.opening.balances') }}</span>
                @else
                    <span class="ui-pill ui-pill-warn">{{ __('ledger.opening.differs', ['amount' => $totals['difference']]) }}</span>
                @endif
            </div>

            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror

            @unless ($locked)
                <div class="sticky bottom-0 -mx-1 flex flex-wrap justify-end gap-2 border-t border-line bg-surface px-1 py-3">
                    @if ($inForce !== null)
                        <button type="button" class="ui-btn ui-btn-danger" wire:click="askReverse">{{ __('ledger.opening.reverse') }}</button>
                    @else
                        <button type="button" class="ui-btn" wire:click="post">{{ __('ledger.opening.post') }}</button>
                        <button type="submit" class="ui-btn ui-btn-primary" wire:loading.attr="disabled" wire:target="save">{{ __('ledger.opening.save') }}</button>
                    @endif
                </div>
            @endunless
        </form>
    </div>

    <section class="flex flex-col gap-3" aria-labelledby="opening-check">
        <h2 id="opening-check" class="m-0 text-lg font-semibold">{{ __('ledger.opening.check') }}</h2>
        <p class="m-0 text-muted">{{ __('ledger.opening.check_intro') }}</p>
        <div class="ui-table-wrap">
            <table class="ui-table">
                <caption class="sr-only">{{ __('ledger.opening.check') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('ledger.books.account') }}</th>
                        <th scope="col" class="text-right">{{ __('ledger.opening.typed') }}</th>
                        <th scope="col" class="text-right">{{ __('ledger.opening.system') }}</th>
                        <th scope="col" class="text-right">{{ __('ledger.opening.difference') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($check as $index => $row)
                        <tr wire:key="check-{{ $index }}">
                            <td>
                                {{ $row['account']?->label() }}
                                @if ($row['from'] !== null)
                                    <span class="block text-sm text-muted">
                                        @if ($row['from']['url'] !== null)
                                            <a href="{{ $row['from']['url'] }}" class="underline">{{ $row['from']['label'] }}</a>
                                        @else
                                            {{ $row['from']['label'] }}
                                        @endif
                                    </span>
                                @endif
                            </td>
                            <td class="text-right tabular-nums">{{ $row['typed'] }}</td>
                            <td class="text-right tabular-nums">{{ $row['system'] }}</td>
                            <td class="text-right tabular-nums">
                                @if ($row['agrees'])
                                    <span class="ui-pill ui-pill-good">{{ __('ledger.opening.agrees') }}</span>
                                @else
                                    <span class="ui-pill ui-pill-warn">{{ $row['difference'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted">{{ __('ledger.opening.check_empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="flex flex-col gap-2" role="status">
            @if ($settled)
                <p class="ui-note ui-note-good m-0">{{ __('ledger.opening.settled') }}</p>
            @endif
            <p @class(['ui-note m-0', 'ui-note-good' => $differing === 0, 'ui-note-warn' => $differing > 0])>
                {{ $differing === 0 ? __('ledger.opening.all_agree') : trans_choice('ledger.opening.accounts_differ', $differing, ['count' => $differing]) }}
            </p>
            <p @class(['ui-note m-0', 'ui-note-good' => $leftSide === null, 'ui-note-warn' => $leftSide !== null])>
                @if ($leftSide === 'debit')
                    {{ __('ledger.opening.left_debit', ['amount' => $left->format()]) }}
                @elseif ($leftSide === 'credit')
                    {{ __('ledger.opening.left_credit', ['amount' => $left->format()]) }}
                @else
                    {{ __('ledger.opening.left', ['amount' => $left->format()]) }}
                @endif
            </p>
        </div>
    </section>
</div>
