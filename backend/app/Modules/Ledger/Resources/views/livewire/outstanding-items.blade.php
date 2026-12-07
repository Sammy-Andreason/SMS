{{--
    A bank's outstanding items at switch-over (OutstandingItems). The bank chosen; with a list standing, its statement
    balance and items read only, with Void (confirm dialog and reason); with none, the statement balance (in credit or
    overdrawn), a row per cheque or deposit (date, reference, description, which way, amount) with add and remove, the
    working against the bank's typed opening figure, and Record. Read only once the switch-over month is closed.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.outstanding.title')" />
    <x-ui::flash />

    <p class="m-0 text-muted">{{ __('ledger.outstanding.intro', ['date' => $switchOver ?? '']) }}</p>
    <p class="m-0"><a href="{{ route('ledger.opening', ['school' => $school]) }}" class="underline">{{ __('ledger.outstanding.back') }}</a></p>

    @if ($locked)
        <p class="ui-note ui-note-warn m-0" role="status">{{ __('ledger.opening.locked') }}</p>
    @endif

    @if ($asking === 'void')
        <x-ui::confirm-dialog :message="__('ledger.outstanding.void_confirm')" reason danger confirm="confirmVoid" cancel="stopAsking" :confirm-label="__('ledger.outstanding.void')" />
    @endif

    @if ($banks === [])
        <p class="ui-note m-0" role="status">{{ __('ledger.outstanding.no_banks') }}</p>
    @else
        <div class="max-w-md">
            <x-ui::field.select name="bank" :label="__('ledger.outstanding.bank')" :options="$banks" :placeholder="false" live />
        </div>
        <p class="m-0">{{ __('ledger.outstanding.figure', ['amount' => $figure]) }}</p>

        @error('formError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror

        @if ($standing !== null)
            <div class="ui-panel flex flex-col gap-3">
                <p class="m-0">{{ __('ledger.outstanding.statement_shown', ['amount' => $standing['statement']]) }}</p>
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <caption class="sr-only">{{ __('ledger.outstanding.items') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('ledger.general.date') }}</th>
                                <th scope="col">{{ __('ledger.outstanding.reference') }}</th>
                                <th scope="col">{{ __('ledger.outstanding.description') }}</th>
                                <th scope="col">{{ __('ledger.outstanding.direction') }}</th>
                                <th scope="col" class="text-right">{{ __('ledger.outstanding.amount') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($standing['items'] as $index => $item)
                                <tr wire:key="standing-{{ $index }}">
                                    <td>{{ $item['date'] }}</td>
                                    <td>{{ $item['reference'] }}</td>
                                    <td>{{ $item['description'] }}</td>
                                    <td>{{ $item['direction'] }}</td>
                                    <td class="text-right tabular-nums">{{ $item['amount'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @unless ($locked)
                    <div class="flex justify-end">
                        <button type="button" class="ui-btn ui-btn-danger" wire:click="askVoid">{{ __('ledger.outstanding.void') }}</button>
                    </div>
                @endunless
            </div>
        @elseif (! $locked)
            <div class="ui-panel">
                <form wire:submit="record" class="flex flex-col gap-4" novalidate
                    x-data x-on:ui-form-invalid.window="$nextTick(() => $el.querySelector('[aria-invalid=true]')?.focus())">
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <x-ui::field.money name="statement" :label="__('ledger.outstanding.statement')" :hint="__('ledger.outstanding.statement_hint')" required />
                        <x-ui::field.toggle name="overdrawn" :label="__('ledger.outstanding.overdrawn')" />
                    </div>

                    <div class="ui-table-wrap">
                        <table class="ui-table">
                            <caption class="sr-only">{{ __('ledger.outstanding.items') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('ledger.general.date') }}</th>
                                    <th scope="col">{{ __('ledger.outstanding.reference') }}</th>
                                    <th scope="col">{{ __('ledger.outstanding.description') }}</th>
                                    <th scope="col">{{ __('ledger.outstanding.direction') }}</th>
                                    <th scope="col" class="text-right">{{ __('ledger.outstanding.amount') }}</th>
                                    <th scope="col"><span class="sr-only">{{ __('ledger.outstanding.remove') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($items as $index => $item)
                                    <tr wire:key="item-{{ $item['key'] }}">
                                        @foreach (['date' => ['date', __('ledger.outstanding.item_date', ['item' => $index + 1])], 'reference' => ['text', __('ledger.outstanding.item_reference', ['item' => $index + 1])], 'description' => ['text', __('ledger.outstanding.item_description', ['item' => $index + 1])]] as $field => [$type, $label])
                                            <td>
                                                <input type="{{ $type }}" class="ui-input" autocomplete="off"
                                                    aria-label="{{ $label }}" wire:model="items.{{ $index }}.{{ $field }}"
                                                    @error('items.'.$index.'.'.$field) aria-invalid="true" @enderror>
                                                @error('items.'.$index.'.'.$field)
                                                    <span class="ui-error" role="alert">{{ $message }}</span>
                                                @enderror
                                            </td>
                                        @endforeach
                                        <td>
                                            <select class="ui-input" aria-label="{{ __('ledger.outstanding.item_direction', ['item' => $index + 1]) }}" wire:model.live="items.{{ $index }}.direction">
                                                @foreach ($directions as $value => $label)
                                                    <option value="{{ $value }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td>
                                            <input type="text" class="ui-input text-right tabular-nums" inputmode="decimal" autocomplete="off"
                                                aria-label="{{ __('ledger.outstanding.item_amount', ['item' => $index + 1]) }}" wire:model.blur="items.{{ $index }}.amount"
                                                @error('items.'.$index.'.amount') aria-invalid="true" @enderror>
                                            @error('items.'.$index.'.amount')
                                                <span class="ui-error" role="alert">{{ $message }}</span>
                                            @enderror
                                        </td>
                                        <td>
                                            <button type="button" class="ui-btn ui-btn-sm" wire:click="removeItem({{ $index }})">{{ __('ledger.outstanding.remove') }}</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div>
                        <button type="button" class="ui-btn ui-btn-sm" wire:click="addItem">{{ __('ledger.outstanding.add') }}</button>
                    </div>

                    <p @class(['ui-note m-0', 'ui-note-good' => $ties, 'ui-note-warn' => ! $ties]) aria-live="polite">
                        {{ __($ties ? 'ledger.outstanding.working_ties' : 'ledger.outstanding.working', ['worked' => $worked, 'figure' => $figure]) }}
                    </p>

                    <div class="flex justify-end">
                        <button type="submit" class="ui-btn ui-btn-primary" wire:loading.attr="disabled" wire:target="record">{{ __('ledger.outstanding.record') }}</button>
                    </div>
                </form>
            </div>
        @endif
    @endif
</div>
