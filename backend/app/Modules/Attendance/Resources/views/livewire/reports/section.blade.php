{{-- One section's attendance over a period: a row per student placed there, and the class percentage. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('attendance.reports.title')" :title="$label" :subtitle="__('attendance.reports.section_subtitle')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('attendance.reports.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <div class="ui-panel flex flex-wrap items-end gap-4 p-4">
        <x-ui::field.select name="kind" :label="__('attendance.reports.period')" :options="$kinds" :placeholder="false" live />
        @if ($kind === 'day')
            <x-ui::field.input name="date" type="date" :label="__('attendance.reports.date')" modifier=".live" />
        @elseif ($kind === 'month')
            <x-ui::field.input name="month" type="month" :label="__('attendance.reports.month')" modifier=".live" />
        @elseif ($kind === 'year')
            <x-ui::field.select name="academicYear" :label="__('attendance.reports.year')" :options="$years" :placeholder="false" live />
        @else
            <x-ui::field.input name="from" type="date" :label="__('attendance.reports.from')" modifier=".live" />
            <x-ui::field.input name="to" type="date" :label="__('attendance.reports.to')" modifier=".live" />
        @endif
    </div>

    @if ($report !== null)
        <p class="m-0 text-muted">
            {{ __('attendance.reports.covers', ['from' => $period?->from->format('j M Y'), 'to' => $period?->to->format('j M Y')]) }}
            <strong class="text-ink">{{ __('attendance.reports.class_percent', ['percent' => number_format($report['percent_present'], 1)]) }}</strong>
        </p>

        @if ($report['rows'] === [])
            <x-ui::empty-state :title="__('attendance.reports.no_students')" />
        @else
            <div class="overflow-x-auto">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('attendance.reports.student') }}</th>
                            <th scope="col" class="text-right">{{ __('attendance.reports.present') }}</th>
                            <th scope="col" class="text-right">{{ __('attendance.reports.absent') }}</th>
                            <th scope="col" class="text-right">{{ __('attendance.reports.leave') }}</th>
                            <th scope="col" class="text-right">{{ __('attendance.reports.left_early') }}</th>
                            <th scope="col" class="text-right">{{ __('attendance.reports.percent') }}</th>
                            <th scope="col" class="text-right">{{ __('attendance.reports.no_roll_call') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['rows'] as $row)
                            <tr wire:key="row-{{ $row['enrolment_id'] }}">
                                <td>{{ $row['name'] }}</td>
                                <td class="text-right tabular-nums">{{ $row['present'] }}</td>
                                <td class="text-right tabular-nums">{{ $row['absent'] }}</td>
                                <td class="text-right tabular-nums">{{ $row['leave'] }}</td>
                                <td class="text-right tabular-nums">{{ $row['left_early'] }}</td>
                                <td class="text-right tabular-nums">{{ number_format($row['percent_present'], 1) }}</td>
                                <td class="text-right tabular-nums">{{ $row['no_roll_call'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
