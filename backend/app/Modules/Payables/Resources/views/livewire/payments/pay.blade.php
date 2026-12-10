{{--
    Pay bills (Payments\Pay): the supplier ($suppliers; their bank as $bank, the account by its last four characters
    only), their bills that still owe something ($rows: number, dates, what it was for, what it owes; a tick and an
    amount each, `bills.<id>.pay` and `bills.<id>.amount`), then the method ($methodOptions), the account it leaves
    ($accountOptions, of the method's kind), the transfer or cheque number ($needsReference), tax deducted, the day paid
    and, after a refusal for a closed month, "Post on today's date instead". $total is what leaves the account. An opening bill waiting to be confirmed is not offered;
    $waitingConfirmation counts them. $bankLineAmount is the amount of the bank line the form was opened from (plan M4), or
    null.
--}}
<x-ui::form-page :eyebrow="__('payables.eyebrow')" :title="__('payables.pay.title')" :back-url="$backUrl" :back-label="__('payables.payments.back')">
    @if ($lineDone !== null)
        {{-- Opened from a statement line matched already (the browser's Back after a save from it): no second save from it (live re-test N9). --}}
        <section class="ui-panel flex flex-col gap-3" role="status">
            <p class="m-0 font-semibold">{{ __('ui.bank_line.done') }}</p>
            <p class="m-0"><a href="{{ $lineDone }}" class="ui-btn">{{ __('ui.bank_line.back') }}</a></p>
        </section>
    @else
    {{-- From a statement line, Save: the voucher is printed from the Reconcile screen that follows (live re-test N7). --}}
    <x-ui::form submit="save" :submit-label="$lineBankFixed ? __('ui.form.save') : __('payables.pay.save')">
        <x-ui::field.select name="supplier" :label="__('payables.bill.supplier')" :options="$suppliers" live required full />
        @if ($bank !== null)
            <p class="m-0 text-muted md:col-span-2">{{ __('payables.pay.bank', ['bank' => $bank]) }}</p>
        @endif

        @if ($supplier !== '')
            <div class="flex flex-col gap-2 md:col-span-2">
                @if ($waitingConfirmation > 0)
                    <p class="ui-note m-0">{{ trans_choice('payables.pay.waiting_confirmation', $waitingConfirmation, ['count' => $waitingConfirmation]) }}</p>
                @endif
                @if ($rows === [])
                    <p class="ui-note m-0">{{ __('payables.pay.nothing_owed') }}</p>
                @else
                    <div class="ui-table-wrap">
                        <table class="ui-table">
                            <caption class="sr-only">{{ __('payables.pay.bills') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('payables.pay.tick') }}</th>
                                    <th scope="col">{{ __('payables.bill.number') }}</th>
                                    <th scope="col">{{ __('payables.bill.date') }}</th>
                                    <th scope="col">{{ __('payables.bill.due_on') }}</th>
                                    <th scope="col">{{ __('payables.bill.description') }}</th>
                                    <th scope="col" class="text-right">{{ __('payables.bill.owed') }}</th>
                                    <th scope="col" class="text-right">{{ __('payables.pay.amount') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr wire:key="bill-{{ $row['id'] }}">
                                        <td>
                                            <input type="checkbox" class="size-4 accent-accent" aria-label="{{ __('payables.pay.tick_bill', ['bill' => $row['number']]) }}" wire:model.live="bills.{{ $row['id'] }}.pay">
                                        </td>
                                        <td><a href="{{ $row['url'] }}" class="underline">{{ $row['number'] }}</a></td>
                                        <td>{{ $row['date'] }}</td>
                                        <td>
                                            {{ $row['dueOn'] }}
                                            @if ($row['overdue'])
                                                <span class="ui-pill ui-pill-warn">{{ __('payables.bill.due.overdue') }}</span>
                                            @endif
                                        </td>
                                        <td>{{ $row['description'] }}</td>
                                        <td class="text-right tabular-nums">{{ $row['owed'] }}</td>
                                        <td>
                                            <input type="text" class="ui-input text-right tabular-nums" inputmode="decimal" autocomplete="off"
                                                aria-label="{{ __('payables.pay.amount_for', ['bill' => $row['number']]) }}" wire:model.live.blur="bills.{{ $row['id'] }}.amount"
                                                @error('bills.'.$row['id'].'.amount') aria-invalid="true" @enderror>
                                            @error('bills.'.$row['id'].'.amount')
                                                <span class="ui-error" role="alert">{{ $message }}</span>
                                            @enderror
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @error('bills')
                    <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
                @enderror
            </div>
        @endif

        <x-ui::field.select name="method" :label="__('payables.payment.method')" :options="$methodOptions" :placeholder="false" live required />
        {{-- From a statement line, its bank only: shown, not changeable (live re-test N6). --}}
        {{-- From a statement line, its bank only: shown as words, not a field (live re-test N6, N8). --}}
        @if ($lineBankFixed)
            <div class="flex flex-col gap-1">
                <span class="ui-label">{{ __('payables.payment.paid_from') }}</span>
                <p class="m-0 font-semibold">{{ $lineBankName }}</p>
                <span class="ui-hint">{{ __('ui.bank_line.from_line') }}</span>
                @error('account')
                    <span class="ui-error" role="alert">{{ $message }}</span>
                @enderror
            </div>
        @else
            <x-ui::field.select name="account" :label="__('payables.payment.paid_from')" :options="$accountOptions" required />
        @endif
        @if ($needsReference)
            <x-ui::field.text name="reference" :label="__('payables.payment.reference')" :hint="__('payables.payment.reference_hint')" maxlength="50" required />
        @endif
        <x-ui::field.money name="withheld" :label="__('payables.payment.withheld')" :hint="__('payables.payment.withheld_hint')" modifier=".live.blur" />
        <x-ui::field.date name="paidOn" :label="__('payables.payment.paid_on')" required />
        <x-ui::field.post-on-today :offer="$offerPostOnToday" :label="__('payables.pay.post_on_today')" :hint="__('payables.pay.post_on_today_hint')" />

        <p class="m-0 font-semibold md:col-span-2" aria-live="polite">{{ __('payables.pay.total', ['total' => $total]) }}</p>
        @if ($bankLineAmount !== null)
            <p class="ui-hint m-0 md:col-span-2">{{ __('payables.pay.bank_line_amount', ['amount' => $bankLineAmount]) }}</p>
        @endif
    </x-ui::form>
    @endif
</x-ui::form-page>
