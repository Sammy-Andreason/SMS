{{-- Mark a student as left: the leaving day, the coming year's enrolment when there is one, then a confirm step. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="__('people.leave.title_for', ['name' => $name])" :subtitle="__('people.leave.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.students.back_to_student') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    @if ($hasLeft)
        <p class="ui-note ui-note-warn m-0">{{ __('people.leave.already_left') }}</p>
    @else
        <div class="ui-panel">
            <x-ui::form submit="askLeave" :submit-label="__('people.leave.submit')">
                <x-ui::field.date name="leftOn" :label="__('people.leave.left_on')" :hint="__('people.leave.left_on_hint')" required />
                @if ($upcoming !== [])
                    <x-ui::field.select name="upcomingEnrolment" :label="__('people.leave.upcoming_choice')" :options="$choices" required
                        :hint="__('people.leave.upcoming', ['years' => implode(', ', $upcoming)])" />
                @endif
            </x-ui::form>
        </div>
    @endif

    @if ($asking === 'leave')
        <x-ui::confirm-dialog :message="$confirm" :warning="__('people.leave.warning')" confirm="save" cancel="stopAsking"
            :danger="true" :confirm-label="__('people.leave.submit')" />
    @endif
</div>
