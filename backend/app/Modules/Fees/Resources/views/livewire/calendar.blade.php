{{--
    The fee calendar of one academic year. The year picker; then, before the calendar is made, the twelve fee months
    as the default would bill them (those after the year ends marked), the choice for those, and "Create default
    calendar"; once made, a table per plan with each row's months and dates (an unused row editable in place), the
    choice again and "Recreate" while nothing is charged; a plan with no rows in the year offers to add them. Last, the
    school's leaver rule (pilot plan F3.1): how far a student who leaves is charged; and its one last day to earn a
    discount by paying in time.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.calendar.title')" :subtitle="__('fees.calendar.subtitle')" />
    <x-fees::setup.tabs current="calendar" :fees-on="true" />

    <x-ui::flash />

    @if ($yearModel === null)
        <x-ui::empty-state :title="__('fees.calendar.no_year')" />
    @else
        <section class="ui-panel flex flex-col gap-3">
            <div class="max-w-[360px]">
                <x-ui::field.select name="year" :label="__('fees.calendar.year')" :options="$yearOptions" :placeholder="false" live />
            </div>
        </section>

        @error('formError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror

        @if (! $made)
            <section class="ui-panel flex flex-col gap-3" aria-labelledby="calendar-default">
                <h2 id="calendar-default" class="m-0 text-[18px]">{{ __('fees.calendar.default_title') }}</h2>
                <p class="m-0 text-muted">{{ __('fees.calendar.default_intro') }}</p>
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <thead><tr><th scope="col">{{ __('fees.calendar.month') }}</th><th scope="col">{{ __('fees.calendar.issue_on') }}</th><th scope="col">{{ __('fees.calendar.due_on') }}</th></tr></thead>
                        <tbody>
                            @foreach ($preview as $row)
                                <tr>
                                    <td>
                                        {{ $row['month'] }}
                                        @if ($row['after'])
                                            <span class="ui-pill ui-pill-warn">{{ __('fees.calendar.after_year_ends') }}</span>
                                        @endif
                                    </td>
                                    <td>{{ $row['issue'] }}</td>
                                    <td>{{ $row['due'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-fees::calendar.choice :choices="$choices" :ends-on="$endsOn" />
                <div><button type="button" class="ui-btn ui-btn-primary" wire:click="create">{{ __('fees.calendar.create') }}</button></div>
            </section>
        @else
            @foreach ($plans as $plan)
                <section class="ui-panel flex flex-col gap-3" aria-labelledby="calendar-{{ $loop->index }}">
                    <h2 id="calendar-{{ $loop->index }}" class="m-0 text-[18px]">{{ $plan['label'] }}</h2>
                    @if ($plan['rows'] === [])
                        <p class="m-0 text-muted">{{ __('fees.calendar.no_plan_rows', ['plan' => $plan['name']]) }}</p>
                        <div><button type="button" class="ui-btn" wire:click="askAddPlan('{{ $plan['value'] }}')">{{ __('fees.calendar.add_plan', ['plan' => $plan['name']]) }}</button></div>
                    @else
                    <div class="overflow-x-auto">
                        <table class="ui-table">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('fees.calendar.seq') }}</th>
                                    <th scope="col">{{ __('fees.calendar.months') }}</th>
                                    <th scope="col">{{ __('fees.calendar.issue_on') }}</th>
                                    <th scope="col">{{ __('fees.calendar.due_on') }}</th>
                                    <th scope="col"><span class="sr-only">{{ __('fees.calendar.actions') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($plan['rows'] as $row)
                                    <tr wire:key="instalment-{{ $row['id'] }}">
                                        <td class="tabular-nums">{{ $row['seq'] }}</td>
                                        <td>{{ $row['months'] }}</td>
                                        @if ($editingId === $row['id'])
                                            <td colspan="3">
                                                <form wire:submit="save" class="flex flex-wrap items-end gap-2" novalidate>
                                                    <x-ui::field.date name="issueOn" :label="__('fees.calendar.issue_on')" required />
                                                    <x-ui::field.date name="dueOn" :label="__('fees.calendar.due_on')" required />
                                                    <button type="submit" class="ui-btn ui-btn-primary">{{ __('ui.form.save') }}</button>
                                                    <button type="button" class="ui-btn" wire:click="cancelEdit">{{ __('ui.confirm.cancel') }}</button>
                                                </form>
                                            </td>
                                        @else
                                            <td>{{ $row['issue'] }}</td>
                                            <td>{{ $row['due'] }}</td>
                                            <td class="text-right">
                                                @if ($row['used'])
                                                    <span class="ui-pill ui-pill-mute">{{ __('fees.calendar.row_in_use') }}</span>
                                                @else
                                                    <button type="button" class="ui-btn" wire:click="edit('{{ $row['id'] }}')"
                                                        aria-label="{{ __('fees.calendar.edit_row', ['plan' => $plan['label'], 'months' => $row['months']]) }}">{{ __('fees.calendar.edit') }}</button>
                                                @endif
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @endif
                </section>
            @endforeach

            <section class="ui-panel flex flex-col gap-3" aria-labelledby="calendar-recreate">
                <h2 id="calendar-recreate" class="m-0 text-[18px]">{{ __('fees.calendar.recreate_title') }}</h2>
                @if ($used)
                    <p class="m-0 text-muted">{{ __('fees.calendar.recreate_used') }}</p>
                @else
                    <p class="m-0 text-muted">{{ __('fees.calendar.recreate_intro') }}</p>
                    <x-fees::calendar.choice :choices="$choices" :ends-on="$endsOn" />
                    <div><button type="button" class="ui-btn" wire:click="askRecreate">{{ __('fees.calendar.recreate') }}</button></div>
                @endif
            </section>
        @endif
    @endif

    <section class="ui-panel flex flex-col gap-3" aria-labelledby="calendar-leaver">
        <h2 id="calendar-leaver" class="m-0 text-[18px]">{{ __('fees.calendar.leaver.title') }}</h2>
        <p class="m-0 text-muted">{{ __('fees.calendar.leaver.hint') }}</p>
        @if ($noHalfYears)
            {{-- The half-year rule falls back to the month rule for a year with no half-yearly rows (R210; final review C, m49). --}}
            <p class="ui-note ui-note-warn m-0" role="status">{{ __('fees.calendar.leaver.no_half_years') }}</p>
        @endif
        <form wire:submit="saveLeaverRule" class="flex flex-wrap items-end gap-2" novalidate>
            <div class="max-w-[360px]">
                <x-ui::field.select name="leaverChargedThrough" :label="__('fees.calendar.leaver.label')" :options="$leaverChoices" :placeholder="false" />
            </div>
            <button type="submit" class="ui-btn ui-btn-primary">{{ __('ui.form.save') }}</button>
        </form>
    </section>

    {{-- The school's one last day to earn a discount by paying in time (the pilot: 31 March), or none. --}}
    <section class="ui-panel flex flex-col gap-3" aria-labelledby="calendar-last-day">
        <h2 id="calendar-last-day" class="m-0 text-[18px]">{{ __('fees.calendar.last_day.title') }}</h2>
        <p class="m-0 text-muted">{{ __('fees.calendar.last_day.hint') }}</p>
        <form wire:submit="saveLastDay" class="flex flex-wrap items-end gap-2" novalidate>
            <div class="max-w-[240px]">
                <x-ui::field.select name="lastDayMonth" :label="__('fees.calendar.last_day.month')" :options="$lastDayMonths" :placeholder="__('fees.calendar.last_day.none')" />
            </div>
            <div class="max-w-[160px]">
                <x-ui::field.text name="lastDayDay" :label="__('fees.calendar.last_day.day')" inputmode="numeric" />
            </div>
            <button type="submit" class="ui-btn ui-btn-primary">{{ __('ui.form.save') }}</button>
        </form>
    </section>

    @if ($asking === 'add-plan')
        <x-ui::confirm-dialog :message="__('fees.calendar.add_plan_confirm', ['plan' => $plans[$askingAbout]['name'] ?? ''])" :warning="__('fees.calendar.add_plan_warning')"
            confirm="addPlan" cancel="stopAsking" :confirm-label="__('fees.calendar.add_plan', ['plan' => $plans[$askingAbout]['name'] ?? ''])" />
    @endif

    @if ($asking === 'recreate')
        <x-ui::confirm-dialog :message="__('fees.calendar.recreate_confirm')" :warning="__('fees.calendar.recreate_warning')"
            confirm="recreate" cancel="stopAsking" :confirm-label="__('fees.calendar.recreate')" />
    @endif
</div>
