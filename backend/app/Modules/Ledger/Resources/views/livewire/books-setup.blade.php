{{--
    Books setup: three steps ($steps; $step is the one open, $index its place), written only at the last step's
    confirm. Once complete ($done), what was set, read-only.
--}}
@php($stepLabels = ['year' => __('ledger.books.step.year'), 'chart' => __('ledger.books.step.chart'), 'banks' => __('ledger.books.step.banks')])
@php($intros = ['year' => __('ledger.books.intro.year'), 'chart' => __('ledger.books.intro.chart'), 'banks' => __('ledger.books.intro.banks')])
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.books.title')" :subtitle="$complete ? null : __('ledger.books.subtitle')" />

    <x-ui::flash />

    @if ($complete)
        <section class="ui-panel flex flex-col gap-4" aria-labelledby="books-done">
            <div class="flex flex-wrap items-center gap-2">
                <h2 id="books-done" class="m-0 text-[18px]">{{ __('ledger.books.done_title') }}</h2>
                <span @class(['ui-pill', $done['ledger'] === 'on' ? 'ui-pill-good' : 'ui-pill-mute'])>{{ __($done['ledger'] === 'on' ? 'ledger.books.ledger_on' : 'ledger.books.ledger_off') }}</span>
            </div>
            @if ($done['ledger'] === 'off')
                <p class="ui-note ui-note-warn m-0">{{ __('ledger.books.ledger_off_hint') }}</p>
            @endif
            <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
                <dt class="text-muted">{{ __('ledger.books.switch_over_date') }}</dt>
                <dd class="m-0">{{ $done['switchOver'] }}</dd>
                @foreach ($done['years'] as $year)
                    <dt class="text-muted">{{ __('ledger.books.financial_year', ['name' => $year['name']]) }}</dt>
                    <dd class="m-0">{{ __('ledger.books.year_range', ['from' => $year['from'], 'to' => $year['to']]) }}</dd>
                @endforeach
                <dt class="text-muted">{{ __('ledger.books.chart') }}</dt>
                <dd class="m-0">{{ __('ledger.books.chart_count', ['count' => $done['accounts']]) }}</dd>
            </dl>
            <section>
                <h3 class="m-0 mb-2 text-[15px]">{{ __('ledger.books.money_accounts') }}</h3>
                <ul class="m-0 flex list-none flex-col gap-1 p-0">
                    @foreach ($done['money'] as $account)
                        <li><span class="text-muted tabular-nums">{{ $account['code'] }}</span> {{ $account['name'] }}</li>
                    @endforeach
                </ul>
            </section>
            @if ($done['next'] !== [])
                <section>
                    <h3 class="m-0 mb-2 text-[15px]">{{ __('ledger.books.next_modules') }}</h3>
                    <ul class="m-0 flex list-none flex-wrap gap-2 p-0">
                        @foreach ($done['next'] as $module)
                            <li>
                                @if ($module['on'])
                                    <a href="{{ $module['url'] }}" class="ui-btn">{{ __('ledger.books.module_on', ['module' => $module['label']]) }}</a>
                                @else
                                    <a href="{{ $module['url'] }}" class="ui-btn ui-btn-primary">{{ __('ledger.books.start_module', ['module' => $module['label']]) }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </section>
    @else
        <ol class="m-0 flex list-none flex-wrap gap-1 p-0" aria-label="{{ __('ledger.books.steps_label') }}">
            @foreach ($steps as $position => $key)
                <li @class(['rounded-full border px-3 py-1 text-[13px] font-semibold', 'border-accent bg-accent text-white' => $position === $index, 'border-line text-ink' => $position < $index, 'border-line text-muted opacity-60' => $position > $index])
                    @if ($position === $index) aria-current="step" @endif>
                    {{ $position + 1 }}. {{ $stepLabels[$key] }}
                </li>
            @endforeach
        </ol>

        <div class="ui-panel">
            <h2 class="mt-0 mb-1 text-[18px]">{{ $stepLabels[$step] }}</h2>
            <p class="mt-0 mb-4 text-muted">{{ $intros[$step] }}</p>

            @php($last = $index === count($steps) - 1)
            <x-ui::form :submit="$last ? 'save' : 'next'" :submit-label="$last ? __('ledger.books.save') : __('ledger.books.next')">
                @if ($step === 'year')
                    <x-ui::field.select name="startMonth" :label="__('ledger.books.start_month')" :hint="__('ledger.books.start_month_hint')" :options="$months" :placeholder="false" required />
                    <x-ui::field.date name="switchOverDate" :label="__('ledger.books.switch_over_date')" :hint="__('ledger.books.switch_over_hint')" required />
                @elseif ($step === 'chart')
                    <div class="md:col-span-2 overflow-x-auto">
                        <table class="w-full text-[14px]">
                            <thead>
                                <tr class="text-left text-muted">
                                    <th class="py-1 pr-3 font-semibold">{{ __('ledger.books.code') }}</th>
                                    <th class="py-1 pr-3 font-semibold">{{ __('ledger.books.account') }}</th>
                                    <th class="py-1 font-semibold">{{ __('ledger.books.type') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($template as $row)
                                    <tr class="border-t border-line">
                                        <td class="py-1 pr-3 tabular-nums">{{ $row['code'] }}</td>
                                        <td @class(['py-1 pr-3', 'pl-4' => $row['child'], 'font-semibold' => $row['group']])>{{ $row['name'] }}</td>
                                        <td class="py-1 text-muted">{{ $row['type'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    @foreach (array_keys($bankAccounts) as $bank)
                        <div class="flex items-end gap-2 md:col-span-2" wire:key="bank-{{ $bank }}">
                            <div class="flex-1">
                                <x-ui::field.text :name="'bankAccounts.'.$bank" :label="$bank === 0 ? __('ledger.books.bank_name') : __('ledger.books.bank_name_more', ['number' => $bank + 1])" :hint="$bank === 0 ? __('ledger.books.bank_name_hint') : null" maxlength="120" required />
                            </div>
                            @if ($bank > 0)
                                <button type="button" class="ui-btn ui-btn-sm" wire:click="removeBank({{ $bank }})">{{ __('ledger.books.remove_bank') }}</button>
                            @endif
                        </div>
                    @endforeach
                    @if ($canAddBank)
                        <div class="md:col-span-2">
                            <button type="button" class="ui-btn ui-btn-sm" wire:click="addBank">{{ __('ledger.books.add_bank') }}</button>
                        </div>
                    @endif
                    <div class="md:col-span-2 flex flex-col gap-2">
                        <p class="m-0">{{ __('ledger.books.cash_accounts', ['accounts' => implode(', ', [...($moneyAccounts['cash'] ?? []), ...($moneyAccounts['petty_cash'] ?? [])])]) }}</p>
                        @if ($yearPreview !== null)
                            <p class="ui-note ui-note-warn m-0">{{ __('ledger.books.confirm_hint', ['from' => $yearPreview['from'], 'to' => $yearPreview['to'], 'date' => $yearPreview['date']]) }}</p>
                        @endif
                    </div>
                @endif
                @if ($index > 0)
                    <x-slot:secondary>
                        <button type="button" class="ui-btn" wire:click="back">{{ __('ledger.books.previous') }}</button>
                    </x-slot:secondary>
                @endif
            </x-ui::form>
        </div>
    @endif
</div>
