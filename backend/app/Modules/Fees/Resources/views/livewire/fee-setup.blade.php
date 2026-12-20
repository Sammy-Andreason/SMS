{{--
    Fee setup by class: the year and section pickers, the defaults filter, the section's students (choose some for
    "set plan for selected"), and one student's billing period and own heads, opened from their row.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.setup.by_class_title')" :subtitle="__('fees.setup.by_class_subtitle')" />

    <x-ui::flash />

    @if ($yearModel === null || $sectionModel === null)
        <x-ui::empty-state :title="__('fees.setup.no_section')" />
    @else
        <section class="ui-panel flex flex-wrap items-end gap-4">
            <div class="min-w-[220px]">
                <x-ui::field.select name="year" :label="__('fees.calendar.year')" :options="$yearOptions" :placeholder="false" live />
            </div>
            <div class="min-w-[180px]">
                <x-ui::field.select name="section" :label="__('fees.setup.section')" :options="$sectionOptions" :placeholder="false" live />
            </div>
            <label class="flex items-center gap-2 pb-2 text-[13.5px]">
                <input type="checkbox" class="size-4 accent-accent" wire:model.live="defaultsOnly">
                {{ __('fees.setup.defaults_only') }}
            </label>
        </section>

        @error('formError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror

        @if (! $hasCalendar)
            <p class="ui-note ui-note-warn m-0">
                {{ __('fees.calendar.missing') }}
                @if ($calendarUrl !== null)
                    <a href="{{ $calendarUrl }}">{{ __('fees.setup.open_calendar') }}</a>
                @endif
            </p>
        @endif

        <section class="ui-panel flex flex-col gap-3" aria-labelledby="fee-setup-students">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="fee-setup-students" class="m-0 text-[18px]">{{ __('fees.setup.students', ['section' => $sectionModel->label()]) }}</h2>
                @if ($hasCalendar && $hasPublished && $rows !== [])
                    <button type="button" class="ui-btn" wire:click="generateNow" wire:loading.attr="disabled" wire:target="generateNow"
                        title="{{ __('fees.setup.generate_now_hint') }}">{{ __('fees.setup.generate_now') }}</button>
                @elseif ($hasCalendar && $rows !== [])
                    <span class="text-muted text-[13px]">{{ __('fees.setup.generate_needs_schedule') }}</span>
                @endif
            </div>
            @if ($rows === [])
                <p class="m-0 text-muted">{{ __($defaultsOnly ? 'fees.setup.none_on_defaults' : 'fees.setup.no_students') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th scope="col"><span class="sr-only">{{ __('fees.setup.choose') }}</span></th>
                                <th scope="col">{{ __('fees.setup.student') }}</th>
                                <th scope="col">{{ __('fees.setup.plan') }}</th>
                                <th scope="col">{{ __('fees.setup.period') }}</th>
                                <th scope="col">{{ __('fees.setup.heads') }}</th>
                                <th scope="col">{{ __('fees.setup.concessions') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('fees.calendar.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="fee-setup-{{ $row['enrolmentId'] }}">
                                    <td>
                                        <input type="checkbox" class="size-4 accent-accent" value="{{ $row['enrolmentId'] }}" wire:model="selected"
                                            aria-label="{{ __('fees.setup.choose_student', ['name' => $row['name']]) }}">
                                    </td>
                                    <td>
                                        <a href="{{ $row['feesUrl'] }}">{{ $row['name'] }}</a>
                                        <span class="block text-muted text-[12.5px]">{{ $row['admissionNo'] }}</span>
                                    </td>
                                    <td>
                                        {{ $row['plan'] }}
                                        @if ($row['planNext'] !== '')
                                            <span class="block text-muted text-[12.5px]">{{ $row['planNext'] }}</span>
                                        @endif
                                        @if ($row['onDefaults'])
                                            <span class="ui-pill ui-pill-mute">{{ __('fees.setup.on_defaults') }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        {{ $row['period'] }}
                                        @if ($row['kind'] !== '')
                                            <span class="block text-muted text-[12.5px]">{{ $row['kind'] }}</span>
                                        @endif
                                    </td>
                                    <td>{{ $row['heads'] === [] ? '—' : implode(', ', $row['heads']) }}</td>
                                    <td>{{ $row['concessions'] === [] ? '—' : implode('; ', $row['concessions']) }}</td>
                                    <td class="text-right">
                                        @if ($hasCalendar)
                                            <button type="button" class="ui-btn" wire:click="edit('{{ $row['enrolmentId'] }}')"
                                                aria-label="{{ __('fees.setup.edit_student', ['name' => $row['name']]) }}">{{ __('fees.setup.edit') }}</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($hasCalendar)
                    <form wire:submit="setPlan" class="flex flex-wrap items-end gap-3 border-t border-line pt-3" novalidate>
                        <div class="min-w-[160px]">
                            <x-ui::field.select name="plan" :label="__('fees.setup.plan')" :options="$planOptions" :placeholder="false" />
                        </div>
                        <div class="min-w-[180px]">
                            <x-ui::field.select name="fromMonth" :label="__('fees.setup.from_month')" :options="$months" :placeholder="false" />
                        </div>
                        <button type="submit" class="ui-btn ui-btn-primary">{{ __('fees.setup.set_plan') }}</button>
                    </form>
                    {{-- Review I1: how a family on instalments earns the yearly discount (MoveToYearlyPlan). --}}
                    @if ($yearlyLastDay !== null)
                        <p class="ui-note m-0" role="note">{{ __('fees.setup.yearly_hint', ['day' => $yearlyLastDay]) }}</p>
                    @endif
                @endif
            @endif
        </section>

        @if ($editing !== null)
            <section class="ui-panel flex flex-col gap-4" aria-labelledby="fee-setup-student">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="fee-setup-student" class="m-0 text-[18px]">{{ __('fees.setup.student_title', ['name' => $editing['name']]) }}</h2>
                    <button type="button" class="ui-btn" wire:click="cancelEdit">{{ __('fees.setup.close') }}</button>
                </div>

                <form wire:submit="savePeriod" class="flex flex-wrap items-end gap-3" novalidate>
                    <div class="min-w-[160px]">
                        <x-ui::field.select name="periodKind" :label="__('fees.setup.period_kind')" :options="$kindOptions" :placeholder="false" />
                    </div>
                    <div class="min-w-[180px]">
                        <x-ui::field.select name="periodFrom" :label="__('fees.setup.period_from')" :options="$months" :placeholder="false" />
                    </div>
                    <div class="min-w-[180px]">
                        <x-ui::field.select name="periodTo" :label="__('fees.setup.period_to')" :options="$months" :placeholder="false" />
                    </div>
                    <button type="submit" class="ui-btn ui-btn-primary">{{ __('fees.setup.save_period') }}</button>
                </form>

                <div class="flex flex-col gap-2">
                    <h3 class="m-0 text-[15px]">{{ __('fees.setup.heads') }}</h3>
                    @if ($editing['allHeads'] === [])
                        <p class="m-0 text-muted">{{ __('fees.setup.no_heads') }}</p>
                    @else
                        <ul class="m-0 flex flex-col gap-2 p-0">
                            @foreach ($editing['allHeads'] as $head)
                                <li class="flex flex-wrap items-center gap-3" wire:key="fee-setup-head-{{ $head['id'] }}">
                                    <span>{{ $head['label'] }}</span>
                                    @if ($head['open'])
                                        <button type="button" class="ui-btn" wire:click="endHead('{{ $head['id'] }}')">{{ __('fees.setup.end_head') }}</button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        <div class="max-w-[220px]">
                            <x-ui::field.select name="endMonth" :label="__('fees.setup.end_month')" :hint="__('fees.setup.end_month_hint')" :options="$months" />
                        </div>
                    @endif

                    @if ($headOptions !== [])
                        <form wire:submit="assignHead" class="flex flex-wrap items-end gap-3" novalidate>
                            <div class="min-w-[160px]">
                                <x-ui::field.select name="chosenHead" :label="__('fees.setup.head')" :options="$headOptions" />
                            </div>
                            <div class="min-w-[180px]">
                                <x-ui::field.select name="headFrom" :label="__('fees.setup.head_from_month')" :options="$months" :placeholder="false" />
                            </div>
                            <div class="min-w-[180px]">
                                <x-ui::field.select name="headTo" :label="__('fees.setup.head_to_month')" :options="$months" :placeholder="__('fees.setup.open_ended')" />
                            </div>
                            <button type="submit" class="ui-btn">{{ __('fees.setup.assign_head') }}</button>
                        </form>
                    @endif
                </div>
            </section>
        @endif
    @endif
</div>
