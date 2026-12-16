{{--
    The staff board on a day (StaffAttendance\Index): the day picker (`day`, $dayLabel in words, no later than $today),
    then four $groups (key, title with its count, rows of id, name and note), each person's Present, Absent and Leave
    buttons while $mayMark.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('leave.eyebrow')" :title="__('staff_attendance.board.title')" :subtitle="$dayLabel" />
    <x-ui::flash />
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror
    @error('day')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    <div class="flex flex-wrap items-end gap-2">
        <x-ui::field.input type="date" name="day" modifier=".live" :label="__('staff_attendance.board.day')" :max="$today" />
    </div>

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
                            @if ($mayMark)
                                <div class="flex gap-2" role="group" aria-label="{{ __('staff_attendance.board.mark_who', ['name' => $row['name']]) }}">
                                    <button type="button" class="ui-btn" wire:click="mark('{{ $row['id'] }}', 'present')" @if ($group['key'] === 'present') aria-pressed="true" @endif>{{ __('staff_attendance.board.mark.present') }}</button>
                                    <button type="button" class="ui-btn" wire:click="mark('{{ $row['id'] }}', 'absent')" @if ($group['key'] === 'absent') aria-pressed="true" @endif>{{ __('staff_attendance.board.mark.absent') }}</button>
                                    <button type="button" class="ui-btn" wire:click="mark('{{ $row['id'] }}', 'leave')" @if ($group['key'] === 'leave') aria-pressed="true" @endif>{{ __('staff_attendance.board.mark.leave') }}</button>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endforeach
</div>
