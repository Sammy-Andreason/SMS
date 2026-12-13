{{-- The attendance reports: the sections the caller may see, each opening its report, and today's absentees. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('attendance.reports.eyebrow')" :title="__('attendance.reports.title')" :subtitle="__('attendance.reports.subtitle')" />

    <x-ui::tabs :tabs="\App\Modules\Attendance\Livewire\Reports\Index::TABS" :current="$current" :label="__('attendance.reports.tabs')"
        :labels="['sections' => __('attendance.reports.tab.sections'), 'absent' => __('attendance.reports.tab.absent')]" />

    @if ($current === 'sections')
        @if ($sections === [])
            <x-ui::empty-state :title="__('attendance.reports.no_sections')" />
        @else
            <ul class="ui-panel m-0 flex list-none flex-col gap-1 p-4">
                @foreach ($sections as $section)
                    <li><a href="{{ $section['url'] }}" class="font-semibold text-accent hover:underline">{{ $section['label'] }}</a></li>
                @endforeach
            </ul>
        @endif
    @else
        @if ($absent === [])
            <x-ui::empty-state :title="__('attendance.reports.no_absentees')" />
        @else
            <div class="overflow-x-auto">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('attendance.reports.student') }}</th>
                            <th scope="col">{{ __('attendance.reports.section') }}</th>
                            <th scope="col">{{ __('attendance.reports.status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($absent as $row)
                            <tr wire:key="absent-{{ $row['student_id'] }}">
                                <td>{{ $row['name'] }}</td>
                                <td>{{ $row['section'] }}</td>
                                <td>{{ $row['status'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
