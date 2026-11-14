{{-- A student's record to read: header (admission no, allergy badge for every viewer, O25), the sections as tabs. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="$name" :subtitle="__('people.students.admission_no_is', ['no' => $student->admission_no])">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.students.back') }}</a>
            @if ($editUrl !== null)
                <a href="{{ $editUrl }}" class="ui-btn ui-btn-primary">{{ __('people.students.edit_button') }}</a>
            @endif
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    <div class="flex flex-wrap gap-2">
        <span @class(['ui-pill', 'ui-pill-good' => $student->status->value === 'active', 'ui-pill-mute' => $student->status->value !== 'active'])>{{ $statusLabel }}</span>
        @if ($allergy)
            <span class="ui-pill ui-pill-warn">{{ __('people.students.allergy') }}</span>
        @endif
    </div>

    <nav class="flex flex-wrap gap-1 border-b border-line" aria-label="{{ __('people.students.tabs_label') }}">
        @foreach ($tabs as $key)
            <button type="button" wire:click="$set('tab', @js($key))"
                @class(['-mb-px border-b-2 px-3 py-2 text-[13.5px] font-semibold', 'border-accent text-accent' => $current === $key, 'border-transparent text-muted hover:text-ink' => $current !== $key])
                @if ($current === $key) aria-current="page" @endif>{{ $sectionLabels[$key] }}</button>
        @endforeach
    </nav>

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
