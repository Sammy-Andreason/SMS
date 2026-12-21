{{-- A student's record to read: header (admission no, allergy badge, O25; other modules' pages about the student; the year-end screens), the sections as tabs. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="$name" :subtitle="__('people.students.admission_no_is', ['no' => $student->admission_no])">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.students.back') }}</a>
            @foreach ($moduleLinks as $link)
                <a href="{{ $link['url'] }}" class="ui-btn">{{ $link['label'] }}</a>
            @endforeach
            @if ($leaveUrl !== null)
                <a href="{{ $leaveUrl }}" class="ui-btn">{{ __($leavingOn === null ? 'people.students.leave_button' : 'people.students.leaving_button') }}</a>
            @endif
            @if ($enrolUrl !== null)
                <a href="{{ $enrolUrl }}" class="ui-btn">{{ __('people.students.enrol_button') }}</a>
            @endif
            @if ($readmitUrl !== null)
                <a href="{{ $readmitUrl }}" class="ui-btn">{{ __('people.students.readmit_button') }}</a>
            @endif
            @if ($editUrl !== null)
                <a href="{{ $editUrl }}" class="ui-btn ui-btn-primary">{{ __('people.students.edit_button') }}</a>
            @endif
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    <div class="flex flex-wrap gap-2">
        <span @class(['ui-pill', 'ui-pill-good' => $student->status->value === 'active', 'ui-pill-mute' => $student->status->value !== 'active'])>{{ $statusLabel }}</span>
        @if ($leftOn !== null)
            <span class="ui-pill ui-pill-mute">{{ __('people.students.left_on', ['day' => $leftOn]) }}</span>
        @endif
        @if ($leavingOn !== null)
            <span class="ui-pill ui-pill-warn">{{ __('people.students.leaving_on', ['day' => $leavingOn]) }}</span>
        @endif
        @if ($allergy)
            <span class="ui-pill ui-pill-warn">{{ __('people.students.allergy') }}</span>
        @endif
    </div>

    <x-ui::tabs :tabs="$tabs" :labels="$sectionLabels" :current="$current" :label="__('people.students.tabs_label')" />

    <div class="ui-panel flex flex-col gap-4">
        @if ($current === 'office')
            <section>
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <h3 class="m-0 text-[15px]">{{ __('people.students.enrolments') }}</h3>
                    @if ($changeSectionUrl !== null)
                        <a href="{{ $changeSectionUrl }}" class="ui-btn">{{ __('people.students.change_section') }}</a>
                    @endif
                </div>
                @if ($enrolments === [])
                    <p class="m-0 text-muted">{{ __('people.students.no_enrolments') }}</p>
                @else
                    <div class="ui-table-wrap">
                        <table class="ui-table">
                            <thead><tr>
                                <th scope="col">{{ __('people.students.year') }}</th>
                                <th scope="col">{{ __('people.students.class') }}</th>
                                <th scope="col">{{ __('people.students.section_col') }}</th>
                                <th scope="col">{{ __('people.students.status_col') }}</th>
                            </tr></thead>
                            <tbody>
                                @foreach ($enrolments as $row)
                                    <tr><td>{{ $row['year'] }}</td><td>{{ $row['class'] }}</td><td>{{ $row['section'] }}</td><td>{{ $row['status'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif

        @if ($pastParents !== [])
            <section class="order-last border-t border-line pt-4">
                <h3 class="mt-0 mb-2 text-[15px]">{{ __('people.students.past_parents') }}</h3>
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <thead><tr>
                            <th scope="col">{{ __('people.students.past_parent') }}</th>
                            <th scope="col">{{ __('people.students.past_parent_slot') }}</th>
                            <th scope="col">{{ __('people.students.past_parent_removed_on') }}</th>
                            <th scope="col">{{ __('people.students.past_parent_reason') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($pastParents as $row)
                                <tr><td>{{ $row['name'] }}</td><td>{{ $row['slot'] }}</td><td>{{ $row['on'] }}</td><td>{{ $row['reason'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($questionnaire !== null)
            <div class="grid gap-3">
                @include('people::livewire.student-record.questionnaire', ['parts' => $questionnaire['parts'], 'details' => $questionnaire['details'], 'editable' => false, 'closable' => true])
            </div>
        @elseif (($summary[$current] ?? []) === [] && $current !== 'office')
            <p class="m-0 text-muted">{{ __('people.students.nothing_recorded') }}</p>
        @else
            @include('people::livewire.student-record.summary', ['summary' => $summary])
        @endif
    </div>
</div>
