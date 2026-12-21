{{-- Mark a student as left: the leaving day (today, earlier, or in advance), the coming year's enrolment when there is one, then a confirm step. A day recorded in advance is shown, and can be changed here or cancelled. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="__('people.leave.title_for', ['name' => $name])" :subtitle="__('people.leave.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.students.back_to_student') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    @if ($hasLeft)
        <p class="ui-note ui-note-warn m-0">{{ __('people.leave.already_left') }}</p>
    @else
        @if ($leavingOn !== null)
            <div class="ui-note ui-note-warn m-0 flex flex-wrap items-center justify-between gap-3">
                <span>{{ __('people.leave.pending', ['name' => $name, 'day' => $leavingOn]) }}</span>
                <button type="button" class="ui-btn" wire:click="askCancel">{{ __('people.leave.cancel_button') }}</button>
            </div>
        @endif
        <div class="ui-panel">
            <x-ui::form submit="askLeave" :submit-label="__($leavingOn === null ? 'people.leave.submit' : 'people.leave.change_submit')">
                <x-ui::field.date name="leftOn" :label="__('people.leave.left_on')" :hint="__('people.leave.left_on_hint')" required />
                @if ($upcoming !== [])
                    <x-ui::field.select name="upcomingEnrolment" :label="__('people.leave.upcoming_choice')" :options="$choices" required
                        :hint="__('people.leave.upcoming', ['years' => implode(', ', $upcoming)])" />
                @endif
            </x-ui::form>
        </div>
    @endif

    @if ($asking === 'leave')
        <x-ui::confirm-dialog :message="$confirm" :warning="$warning" confirm="save" cancel="stopAsking"
            :danger="true" :confirm-label="__($ahead ? 'people.leave.submit_ahead' : 'people.leave.submit')" />
    @endif
    @if ($asking === 'cancel')
        <x-ui::confirm-dialog :message="$confirm" :warning="$warning" confirm="cancelLeaving" cancel="stopAsking"
            :confirm-label="__('people.leave.cancel_button')" />
    @endif
</div>
