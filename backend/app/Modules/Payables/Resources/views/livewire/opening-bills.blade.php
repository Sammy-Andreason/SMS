{{--
    Suppliers' opening bills (OpeningBills): what the school owed each supplier at the switch-over ($switchOver), each
    row opening its bill's page (marked waiting for confirmation, or naming who confirmed it, review I1), with the total
    still standing; then the form to record another, shown only while the
    switch-over month is open ($locked hides it).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('payables.eyebrow')" :title="__('payables.opening.title')" />
    <x-ui::flash />

    @if ($switchOver === null)
        <p class="ui-note ui-note-warn m-0" role="status">{{ __('payables.opening.not_set_up') }}</p>
    @else
        <p class="m-0 text-muted">{{ __('payables.opening.intro', ['date' => $switchOver]) }}</p>
        @if ($locked)
            <p class="ui-note ui-note-warn m-0" role="status">{{ __('payables.opening.locked') }}</p>
        @endif
    @endif

    <section class="flex flex-col gap-3" aria-labelledby="opening-bills-list">
        <h2 id="opening-bills-list" class="m-0 text-lg font-semibold">{{ __('payables.opening.list') }}</h2>
        <div class="ui-table-wrap">
            <table class="ui-table">
                <caption class="sr-only">{{ __('payables.opening.list') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('payables.bill.supplier') }}</th>
                        <th scope="col">{{ __('payables.bill.number') }}</th>
                        <th scope="col">{{ __('payables.bill.date') }}</th>
                        <th scope="col">{{ __('payables.bill.due_on') }}</th>
                        <th scope="col">{{ __('payables.bill.description') }}</th>
                        <th scope="col" class="text-right">{{ __('payables.opening.amount') }}</th>
                        <th scope="col" class="text-right">{{ __('payables.bill.owed') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr wire:key="opening-{{ $row['id'] }}">
                            <td>{{ $row['supplier'] }}</td>
                            <td>{{ $row['number'] }}</td>
                            <td>{{ $row['billDate'] }}</td>
                            <td>{{ $row['dueOn'] }}</td>
                            <td>
                                <a href="{{ $row['url'] }}" class="underline">{{ $row['description'] }}</a>
                                @if ($row['void'])
                                    <span class="ui-pill">{{ __('payables.bill.status.void') }}</span>
                                @elseif ($row['waiting'])
                                    <span class="ui-pill">{{ __('payables.opening.waiting_confirmation') }}</span>
                                @elseif ($row['confirmedBy'] !== null)
                                    <span class="block text-sm text-muted">{{ __('payables.opening.confirmed_by', ['name' => $row['confirmedBy']]) }}</span>
                                @endif
                            </td>
                            <td class="text-right tabular-nums">{{ $row['amount'] }}</td>
                            <td class="text-right tabular-nums">{{ $row['owed'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-muted">{{ __('payables.opening.empty') }}</td></tr>
                    @endforelse
                </tbody>
                @if ($rows !== [])
                    <tfoot>
                        <tr class="font-semibold">
                            <td colspan="5">{{ __('payables.opening.total') }}</td>
                            <td class="text-right tabular-nums">{{ $total }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </section>

    @unless ($locked)
        <section class="ui-panel flex flex-col gap-3" aria-labelledby="opening-bills-new">
            <h2 id="opening-bills-new" class="m-0 text-lg font-semibold">{{ __('payables.opening.new') }}</h2>
            <x-ui::form submit="save" :submit-label="__('payables.opening.save')">
                <x-ui::field.select name="supplier" :label="__('payables.bill.supplier')" :options="$suppliers" required />
                <x-ui::field.text name="supplierBillNo" :label="__('payables.bill.number')" :hint="__('payables.bill.number_hint')" maxlength="50" />
                <x-ui::field.date name="billDate" :label="__('payables.bill.date')" :hint="__('payables.opening.bill_date_hint')" required />
                <x-ui::field.date name="dueOn" :label="__('payables.bill.due_on')" :hint="__('payables.opening.due_on_hint')" required />
                <x-ui::field.money name="amount" :label="__('payables.opening.amount')" required />
                <x-ui::field.text name="description" :label="__('payables.bill.description')" required full />
            </x-ui::form>
        </section>
    @endunless
</div>
