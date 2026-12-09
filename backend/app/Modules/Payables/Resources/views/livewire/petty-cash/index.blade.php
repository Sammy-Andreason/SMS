{{--
    The petty cash float (PettyCash\Index): the float chosen ($accounts) and the month ($months); its balance now
    ($balance), the float level ($float) and what a top-up would be ($topUp; "Top up" links to Banking's transfer form
    when $topUpUrl is given, else, when a top-up is due, $topUpNote: who records it, or that it needs Banking); the last count ($lastCount); the month's book
    ($rows from $opening: each voucher with the balance after it, a voided one struck through, its money back and other
    entries on rows of their own); Record a voucher and Count the cash ($voucherUrl, $countUrl) for the accountant.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('payables.eyebrow')" :title="__('payables.petty_cash.title')" :subtitle="__('payables.petty_cash.subtitle')">
        @if ($voucherUrl !== null)
            <a href="{{ $voucherUrl }}" class="ui-btn ui-btn-primary">{{ __('payables.petty_cash.record') }}</a>
        @endif
        @if ($countUrl !== null)
            <a href="{{ $countUrl }}" class="ui-btn">{{ __('payables.cash_count.title') }}</a>
        @endif
    </x-ui::page-header>

    <x-ui::flash />

    @if ($accounts === [])
        <p class="ui-note ui-note-warn m-0">{{ __('payables.petty_cash.no_float') }}</p>
    @else
        <section class="ui-panel flex flex-col gap-3">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                @if (count($accounts) > 1)
                    <x-ui::field.select name="account" :label="__('payables.petty_cash.float_account')" :options="$accounts" :placeholder="false" live />
                @endif
                <x-ui::field.select name="month" :label="__('payables.petty_cash.month')" :options="$months" :placeholder="false" live />
            </div>
            <dl class="m-0 grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-3">
                <div><dt class="text-muted">{{ __('payables.petty_cash.balance') }}</dt><dd class="m-0 tabular-nums text-[20px] font-semibold">{{ $balance }}</dd></div>
                <div><dt class="text-muted">{{ __('payables.petty_cash.float_level') }}</dt><dd class="m-0 tabular-nums">{{ $float }}</dd></div>
                <div><dt class="text-muted">{{ __('payables.petty_cash.top_up_amount') }}</dt><dd class="m-0 tabular-nums">{{ $topUp }}</dd></div>
            </dl>
            @if ($topUpUrl !== null)
                <div><a href="{{ $topUpUrl }}" class="ui-btn">{{ __('payables.petty_cash.top_up') }}</a></div>
            @elseif ($topUpNote !== null)
                <p class="ui-note m-0">{{ $topUpNote }}</p>
            @endif
            @if ($lastCount !== null)
                <p @class(['ui-note m-0', 'ui-note-good' => $lastCount['agrees'], 'ui-note-warn' => ! $lastCount['agrees']])>
                    {{ __('payables.petty_cash.last_count') }}:
                    {{ __('payables.petty_cash.last_count_line', ['date' => $lastCount['date'], 'counted' => $lastCount['counted'], 'ledger' => $lastCount['ledger']]) }}
                    @if ($lastCount['note'] !== null) ({{ $lastCount['note'] }}) @endif
                    @if ($lastCount['moved']) {{ __('payables.petty_cash.last_count_moved') }} @endif
                </p>
            @else
                <p class="ui-note m-0">{{ __('payables.petty_cash.never_counted') }}</p>
            @endif
        </section>

        @if ($rows === [])
            <p class="ui-note m-0">{{ __('payables.petty_cash.none_this_month') }}</p>
        @else
            <div class="ui-table-wrap">
                <table class="ui-table">
                    <caption class="sr-only">{{ __('payables.petty_cash.book') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('payables.petty_cash.date') }}</th>
                            <th scope="col">{{ __('payables.petty_cash.voucher_no') }}</th>
                            <th scope="col">{{ __('payables.petty_cash.payee') }}</th>
                            <th scope="col">{{ __('payables.petty_cash.description') }}</th>
                            <th scope="col" class="text-right">{{ __('payables.petty_cash.out') }}</th>
                            <th scope="col" class="text-right">{{ __('payables.petty_cash.in') }}</th>
                            <th scope="col" class="text-right">{{ __('payables.petty_cash.balance_after') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @if ($opening !== null)
                            <tr>
                                <td colspan="6">{{ __('payables.petty_cash.opening') }}</td>
                                <td class="text-right tabular-nums">{{ $opening }}</td>
                            </tr>
                        @endif
                        @foreach ($rows as $row)
                            <tr wire:key="row-{{ $row['key'] }}" @class(['line-through text-muted' => $row['voided']])>
                                <td>{{ $row['date'] }}</td>
                                <td>
                                    @if ($row['url'] !== null)
                                        <a href="{{ $row['url'] }}" class="underline">{{ $row['voucherNo'] }}</a>
                                    @endif
                                </td>
                                <td>{{ $row['payee'] }}</td>
                                <td>{{ $row['description'] }}</td>
                                <td class="text-right tabular-nums">{{ $row['out'] }}</td>
                                <td class="text-right tabular-nums">{{ $row['in'] }}</td>
                                <td class="text-right tabular-nums">{{ $row['balance'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
