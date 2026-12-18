{{--
    The staff board on a day (StaffAttendance\Index): the day picker (`day`, $dayLabel in words, no later than $today),
    then four $groups (key, title with its count, rows of id, name, note and the marks it offers), each person's marks
    (Present, Absent and Leave; Present alone on approved leave) while $mayMark, each sending the group it was drawn in.
    On a day nobody works, $notSchoolDay says so (and $groups is empty unless someone has a row that day). On a
    students-away day someone works, $studentsAway says how many do; a row with no marks has no buttons.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('leave.eyebrow')" :title="__('staff_attendance.board.title')" :subtitle="$dayLabel" />
    <x-ui::flash />
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror
    {{-- The day's own message (a later day shows today) is under the Day field, never here as well (browser test N1). --}}

    <div class="flex flex-wrap items-end gap-2">
        <x-ui::field.input type="date" name="day" modifier=".live" :label="__('staff_attendance.board.day')" :max="$today" />
    </div>

    @if ($notSchoolDay !== null)
        <p class="ui-note m-0">{{ $notSchoolDay }}</p>
    @endif
    @if ($studentsAway !== null)
        <p class="ui-note m-0">{{ $studentsAway }}</p>
    @endif

    @foreach ($groups as $group)
        <section class="ui-panel flex flex-col gap-2" aria-labelledby="staff-group-{{ $group['key'] }}">
            <h2 id="staff-group-{{ $group['key'] }}" class="m-0 text-[18px]">{{ $group['title'] }}</h2>
            @if ($group['rows'] === [])
                <p class="ui-hint m-0">{{ __('staff_attendance.board.no_one') }}</p>
            @else
                <ul class="m-0 flex list-none flex-col gap-2 p-0">
                    @foreach ($group['rows'] as $row)
                        <li class="flex flex-wrap items-center justify-between gap-3" wire:key="staff-{{ $row['id'] }}">
                            <div class="flex flex-col">
                                <span>{{ $row['name'] }}</span>
                                <span class="ui-hint">{{ $row['note'] }}</span>
                            </div>
                            @if ($mayMark && $row['marks'] !== [])
                                <div class="flex gap-2" role="group" aria-label="{{ __('staff_attendance.board.mark_who', ['name' => $row['name']]) }}">
                                    @foreach (array_intersect_key(['present' => __('staff_attendance.board.mark.present'), 'absent' => __('staff_attendance.board.mark.absent'), 'leave' => __('staff_attendance.board.mark.leave')], array_flip($row['marks'])) as $status => $label)
                                        <button type="button" class="ui-btn" wire:click="mark('{{ $row['id'] }}', '{{ $status }}', '{{ $group['key'] }}')" @if ($group['key'] === $status) aria-pressed="true" @endif>{{ $label }}</button>
                                    @endforeach
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endforeach
</div>
