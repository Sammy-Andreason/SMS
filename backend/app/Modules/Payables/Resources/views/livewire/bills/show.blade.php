{{--
    One bill (Bills\Show): its state, details, lines and photo; its journal once approved ($journal, linked by
    $journalUrl for whoever may open it); Edit and Submit while a draft ($editUrl); Copy to a new draft when rejected.
--}}
@php($status = $bill->status)
<x-ui::form-page :eyebrow="__('payables.eyebrow')" :title="$bill->description" :back-url="$backUrl" :back-label="__('payables.bills.back')">
    <div class="flex flex-col gap-4">
        <x-ui::flash />

        @if ($status === \App\Modules\Payables\BillStatus::Draft)
            <p class="ui-note m-0" role="status">{{ __('payables.bill.state.draft') }}</p>
        @elseif ($status === \App\Modules\Payables\BillStatus::Submitted)
            <p class="ui-note ui-note-warn m-0" role="status">{{ __('payables.bill.state.submitted') }}</p>
        @elseif ($status === \App\Modules\Payables\BillStatus::Approved)
            <p class="ui-note ui-note-good m-0" role="status">
                @if ($journal !== null && $journalUrl !== null)
                    <a href="{{ $journalUrl }}" class="underline">{{ __('payables.bill.state.approved', ['journal' => $journal['journal_no']]) }}</a>
                @else
                    {{ __('payables.bill.state.approved', ['journal' => $journal['journal_no'] ?? '']) }}
                @endif
            </p>
        @elseif ($status === \App\Modules\Payables\BillStatus::Rejected)
            <div class="ui-note ui-note-bad m-0" role="status">
                <p class="m-0">{{ __('payables.bill.state.rejected') }}</p>
                <p class="m-0">{{ __('payables.bill.state.rejected_reason', ['reason' => $bill->decision_reason ?? '']) }}</p>
            </div>
        @else
            <p class="ui-note m-0" role="status">{{ __('payables.bill.state.void') }}</p>
        @endif

        <dl class="m-0 grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
            <div><dt class="text-muted">{{ __('payables.bill.supplier') }}</dt><dd class="m-0">{{ $bill->supplier->name }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.bill.number') }}</dt><dd class="m-0">{{ $bill->supplier_bill_no ?? __('payables.bill.no_number') }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.bill.date') }}</dt><dd class="m-0">{{ $bill->bill_date->format('j M Y') }}</dd></div>
            <div><dt class="text-muted">{{ __('payables.bill.due_on') }}</dt><dd class="m-0">{{ $bill->due_on->format('j M Y') }}</dd></div>
            @if ($bill->entry_date !== null && ! $bill->entry_date->equalTo($bill->bill_date))
                <div><dt class="text-muted">{{ __('payables.bill.entry_date') }}</dt><dd class="m-0">{{ $bill->entry_date->format('j M Y') }}</dd></div>
            @endif
            <div><dt class="text-muted">{{ __('payables.bill.total') }}</dt><dd class="m-0 tabular-nums">{{ $bill->total_amount->format() }}</dd></div>
            @if ($owed !== null)
                <div><dt class="text-muted">{{ __('payables.bill.owed') }}</dt><dd class="m-0 tabular-nums">{{ $owed }}</dd></div>
            @endif
            @if ($submittedBy !== null)
                <div><dt class="text-muted">{{ __('payables.bill.submitted_by') }}</dt><dd class="m-0">{{ $submittedBy }}</dd></div>
            @endif
            @if ($decidedBy !== null)
                <div><dt class="text-muted">{{ __('payables.bill.decided_by') }}</dt><dd class="m-0">{{ $decidedBy }}</dd></div>
            @endif
            <div>
                <dt class="text-muted">{{ __('payables.bill.photo') }}</dt>
                <dd class="m-0">
                    @if ($bill->photo_file_id !== null)
                        <button type="button" class="ui-btn ui-btn-sm" wire:click="openPhoto">{{ __('payables.bill.open_photo') }}</button>
                    @else
                        {{ __('payables.bill.no_photo') }}
                    @endif
                </dd>
            </div>
        </dl>

        <div class="ui-table-wrap">
            <table class="ui-table">
                <caption class="sr-only">{{ __('payables.bill.lines') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('payables.bill.account') }}</th>
                        <th scope="col">{{ __('payables.bill.line_description') }}</th>
                        <th scope="col" class="text-right">{{ __('payables.bill.amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $index => $line)
                        <tr wire:key="line-{{ $index }}">
                            <td>{{ $line['account'] }}</td>
                            <td>{{ $line['description'] }}</td>
                            <td class="text-right tabular-nums">{{ $line['amount'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @error('formError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror

        <div class="flex flex-wrap justify-end gap-2">
            @if ($editUrl !== null)
                <a href="{{ $editUrl }}" class="ui-btn">{{ __('payables.bills.edit_button') }}</a>
                <button type="button" class="ui-btn ui-btn-primary" wire:click="submit">{{ __('payables.bills.submit') }}</button>
            @endif
            @if ($status === \App\Modules\Payables\BillStatus::Rejected)
                <button type="button" class="ui-btn ui-btn-primary" wire:click="copy">{{ __('payables.bills.copy') }}</button>
            @endif
        </div>
    </div>
</x-ui::form-page>
