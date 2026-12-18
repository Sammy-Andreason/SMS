{{--
    One staff member's leave (Balances\Staff): the year picker ($years), Adjust for leave.balance.adjust holders
    ($mayAdjust: a type of $adjustTypes, days and a note, for $adjustYear, offered only when that is the year shown,
    $adjustHere, else a note naming it; $lateUntil, the last day it may be, when that is the year before; else
    $lateOpen, the year before while it may still be, until $lateOpenUntil), then per type ($sections) its balance's
    parts and the year's ledger lines (date, what, days, the note or the request's dates). Year names are as shown.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('leave.eyebrow')" :title="__('leave.staff.title', ['name' => $staff->name])" :subtitle="__('leave.staff.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('leave.staff.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <x-ui::flash />

    <div class="flex flex-wrap items-end gap-2">
        <x-ui::field.select name="year" :label="__('leave.balances.year')" :options="$years" :placeholder="false" live />
    </div>

    @if ($mayAdjust && ! $adjustHere)
        <p class="ui-note m-0">{{ __('leave.adjust.other_year', ['year' => $shownYear, 'current' => $adjustYear]) }}</p>
    @elseif ($mayAdjust)
        <section class="ui-panel" aria-labelledby="adjust-heading">
            <h2 id="adjust-heading" class="mt-0 text-lg">{{ __('leave.adjust.title', ['year' => $adjustYear]) }}</h2>
            @if ($lateUntil !== null)
                <p class="ui-note mt-0">{{ __('leave.adjust.late_hint', ['year' => $adjustYear, 'date' => $lateUntil]) }}</p>
            @elseif ($lateOpen !== null)
                <p class="ui-note mt-0">{{ __('leave.adjust.late_open', ['year' => $lateOpen, 'date' => $lateOpenUntil]) }}</p>
            @endif
            <x-ui::form submit="saveAdjustment" :submit-label="__('leave.adjust.save')">
                <x-ui::field.select name="adjustType" :label="__('leave.adjust.type')" :options="$adjustTypes" required />
                <x-ui::field.text name="adjustDays" :label="__('leave.adjust.days')" :hint="__('leave.adjust.days_hint')" required />
                <x-ui::field.text name="adjustNote" :label="__('leave.adjust.note')" :hint="__('leave.adjust.note_hint')" full required maxlength="200" />
            </x-ui::form>
        </section>
    @endif

    @forelse ($sections as $section)
        @php($balance = $section['balance'])
        <section class="ui-panel flex flex-col gap-3" wire:key="type-{{ $balance->typeId }}" aria-labelledby="type-{{ $balance->typeId }}">
            <h2 id="type-{{ $balance->typeId }}" class="m-0 text-lg">{{ $balance->typeName }}</h2>
            @unless ($balance->opened)
                <p class="ui-note ui-note-warn m-0">{{ __('leave.staff.not_opened', ['year' => $shownYear]) }}</p>
            @endunless
            <dl class="grid grid-cols-2 gap-x-4 gap-y-1 md:grid-cols-5">
                @foreach ($section['parts'] as [$label, $days])
                    <div>
                        <dt class="text-muted">{{ $label }}</dt>
                        <dd class="m-0 tabular-nums">{{ $days }}</dd>
                    </div>
                @endforeach
            </dl>
            @if ($section['lines'] === [])
                <p class="m-0 text-muted">{{ __('leave.staff.no_lines') }}</p>
            @else
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('leave.staff.line_date') }}</th>
                                <th scope="col">{{ __('leave.staff.line_kind') }}</th>
                                <th scope="col" class="text-right">{{ __('leave.staff.line_days') }}</th>
                                <th scope="col">{{ __('leave.staff.line_about') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($section['lines'] as $line)
                                <tr>
                                    <td>{{ $line['date'] }}</td>
                                    <td>{{ $line['kind'] }}</td>
                                    <td class="text-right tabular-nums">{{ $line['days'] }}</td>
                                    <td>{{ $line['about'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @empty
        <x-ui::empty-state :title="__('leave.staff.no_types')" />
    @endforelse
</div>
