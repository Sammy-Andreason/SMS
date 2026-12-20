{{--
    The fee schedule of one academic year. The year picker and the year's versions; then the version shown: a draft
    as a form (a section per head with a money field for every class and each class, the plan discounts and the days to pay
    within to earn each, the plan totals as calculated (each instalment a new month falls inside as it is charged, split at $effectiveLabel), Save
    draft, and Publish with its month and a confirm), a published one read-only.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.schedule.title')" :subtitle="__('fees.schedule.subtitle')" />
    <x-fees::setup.tabs current="schedule" :fees-on="true" />

    <x-ui::flash />

    @if ($yearModel === null)
        <x-ui::empty-state :title="__('fees.schedule.no_year')" />
    @else
        <section class="ui-panel flex flex-col gap-3">
            <div class="max-w-[360px]">
                <x-ui::field.select name="year" :label="__('fees.schedule.year')" :options="$yearOptions" :placeholder="false" live />
            </div>
            @if ($versions !== [])
                <nav aria-label="{{ __('fees.schedule.versions') }}" class="flex flex-wrap gap-2">
                    @foreach ($versions as $item)
                        <a href="{{ route('fees.schedule', ['school' => app(\App\Platform\Tenancy\CurrentSchool::class)->require(), 'year' => $yearModel->id, 'version' => $item['id']]) }}"
                            @class(['ui-pill', 'ui-pill-good' => $item['current'], 'ui-pill-mute' => ! $item['current']])
                            @if ($item['current']) aria-current="page" @endif>{{ $item['label'] }}</a>
                    @endforeach
                </nav>
            @endif
            @if (! $hasDraft)
                <div class="flex flex-wrap items-center gap-3">
                    <p class="m-0 text-muted">{{ __($shown === null ? 'fees.schedule.no_version' : 'fees.schedule.no_draft') }}</p>
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="startDraft">{{ __('fees.schedule.start_draft') }}</button>
                </div>
            @endif
        </section>

        @if ($shown !== null && $shown->isDraft())
            <x-ui::form submit="save" :submit-label="__('fees.schedule.save')">
                @foreach ($heads as $head)
                    <fieldset class="m-0 flex flex-col gap-3 border-0 p-0 md:col-span-2">
                        <legend class="mb-1 text-[16px] font-semibold">
                            {{ $head->name }}
                            <span class="text-[13px] font-normal text-muted">{{ __($head->basis === \App\Modules\Fees\FeeBasis::Plan ? 'fees.schedule.per_month' : 'fees.schedule.whole_amount') }}</span>
                        </legend>
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <x-ui::field.money :name="'amounts.'.$head->id.'.'.\App\Modules\Fees\Livewire\Schedule::EVERY_CLASS" :label="__('fees.schedule.every_class')" />
                            @foreach ($classes as $classId => $className)
                                <x-ui::field.money :name="'amounts.'.$head->id.'.'.$classId" :label="$className" />
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach

                <fieldset class="m-0 flex flex-col gap-3 border-0 p-0 md:col-span-2">
                    <legend class="mb-1 text-[16px] font-semibold">{{ __('fees.schedule.discounts') }}</legend>
                    @if ($lastDay !== null)
                        <p class="ui-note m-0" role="note">{{ __('fees.schedule.last_day_note', ['day' => $lastDay]) }}</p>
                    @endif
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        @foreach ($planLabels as $plan => $planLabel)
                            <div class="flex flex-col gap-2">
                                <x-ui::field.text :name="'planRates.'.$plan" :label="__('fees.schedule.discount_for', ['plan' => $planLabel])" :hint="__('fees.schedule.discount_hint')" inputmode="decimal" />
                                <x-ui::field.text :name="'planPayBy.'.$plan" :label="__('fees.schedule.pay_by_for', ['plan' => $planLabel])" :hint="__('fees.schedule.pay_by_hint')" inputmode="numeric" />
                            </div>
                        @endforeach
                    </div>
                </fieldset>

                <x-slot:secondary>
                    <div class="flex flex-wrap items-end gap-2">
                        <div class="min-w-[180px]">
                            <x-ui::field.select name="effectiveFrom" :label="__('fees.schedule.effective_from')" :options="$months" :placeholder="false" />
                        </div>
                        <button type="button" class="ui-btn" wire:click="askPublish">{{ __('fees.schedule.publish') }}</button>
                    </div>
                </x-slot:secondary>
            </x-ui::form>
        @elseif ($shown !== null)
            <section class="ui-panel flex flex-col gap-3" aria-labelledby="schedule-published">
                <h2 id="schedule-published" class="m-0 text-[18px]">{{ __('fees.schedule.version_published', ['month' => $shown->effective_from->translatedFormat('F Y')]) }}</h2>
                <p class="m-0 text-muted">{{ __('fees.schedule.read_only') }}</p>
                @if ($publishedLines === [])
                    <p class="m-0">{{ __('fees.schedule.prices_nothing') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="ui-table">
                            <thead><tr><th scope="col">{{ __('fees.schedule.head') }}</th><th scope="col">{{ __('fees.schedule.class') }}</th><th scope="col" class="text-right">{{ __('fees.schedule.amount') }}</th></tr></thead>
                            <tbody>
                                @foreach ($publishedLines as [$headName, $className, $amount])
                                    <tr><td>{{ $headName }}</td><td>{{ $className }}</td><td class="text-right tabular-nums">{{ $amount }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
                    @foreach ($planLabels as $plan => $planLabel)
                        <dt class="text-muted">{{ __('fees.schedule.discount_for', ['plan' => $planLabel]) }}</dt>
                        <dd class="m-0">
                            @if (($publishedPayBy[$plan] ?? null) !== null && $lastDay !== null)
                                {{ __('fees.schedule.discount_pay_by_day', ['rate' => $publishedRates[$plan] ?? '0', 'day' => $lastDay]) }}
                            @elseif (($publishedPayBy[$plan] ?? null) !== null)
                                {{ __('fees.schedule.discount_pay_by', ['rate' => $publishedRates[$plan] ?? '0', 'days' => $publishedPayBy[$plan]]) }}
                            @else
                                {{ $publishedRates[$plan] ?? '0' }}%
                            @endif
                        </dd>
                    @endforeach
                </dl>
            </section>
        @endif

        @if ($totals !== [])
            <section class="ui-panel flex flex-col gap-3" aria-labelledby="schedule-totals">
                <h2 id="schedule-totals" class="m-0 text-[18px]">{{ __('fees.schedule.totals') }}</h2>
                <p class="m-0 text-muted">{{ __('fees.schedule.totals_hint') }}</p>
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('fees.schedule.head') }}</th>
                                @foreach ($planLabels as $planLabel)
                                    <th scope="col" class="text-right">{{ $planLabel }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($totals as $row)
                                <tr>
                                    <td>{{ $row['label'] }}</td>
                                    @foreach (array_keys($planLabels) as $plan)
                                        <td class="text-right tabular-nums">
                                            @isset($row['plans'][$plan])
                                                {{ __('fees.schedule.instalments', ['count' => $row['plans'][$plan]['count'], 'amount' => $row['plans'][$plan]['each']]) }}
                                                <span class="block text-muted">{{ __('fees.schedule.year_total', ['amount' => $row['plans'][$plan]['year']]) }}</span>
                                                @if ($row['plans'][$plan]['less'] !== null)
                                                    <span class="block text-muted">{{ __('fees.schedule.less_if_paid_in_time', ['amount' => $row['plans'][$plan]['less']]) }}</span>
                                                @endif
                                                @foreach ($row['plans'][$plan]['split'] as $part)
                                                    <span class="block text-muted">{{ __('fees.schedule.split_instalment', ['effective' => $effectiveLabel, 'month' => $part['month'], 'amount' => $part['amount']]) }}</span>
                                                @endforeach
                                            @else
                                                —
                                            @endisset
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endif

    @if ($confirming)
        <x-ui::confirm-dialog :message="__('fees.schedule.publish_confirm', ['month' => $months[$effectiveFrom] ?? $effectiveFrom])" :warning="__('fees.schedule.publish_warning')"
            confirm="publish" cancel="cancelPublish" :confirm-label="__('fees.schedule.publish')" />
    @endif
</div>
