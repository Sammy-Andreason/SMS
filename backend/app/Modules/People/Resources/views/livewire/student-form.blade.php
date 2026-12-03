{{--
    Add a student (the paper form's steps, checked one by one, saved at the end) or edit one (the same sections as
    tabs: the student's own saved together, the others each on their own; a save stays on the page). $current is
    the step or tab open; the sections are in student-record/*.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="$title">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.students.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    @if ($recordId === null)
        <ol class="m-0 flex list-none flex-wrap gap-1 p-0" aria-label="{{ __('people.students.steps_label') }}">
            @foreach ($steps as $index => $key)
                <li>
                    <button type="button" wire:click="goToStep({{ $index }})" @disabled($index > $reached)
                        @class(['rounded-full border px-3 py-1 text-[13px] font-semibold', 'border-accent bg-accent text-white' => $index === $step, 'border-line text-ink hover:border-accent' => $index !== $step && $index <= $reached, 'border-line text-muted opacity-60' => $index > $reached])
                        @if ($index === $step) aria-current="step" @endif>
                        {{ $index + 1 }}. {{ $sectionLabels[$key] }}
                    </button>
                </li>
            @endforeach
        </ol>
    @else
        <x-ui::tabs :tabs="$tabs" :labels="$sectionLabels" :current="$current" :label="__('people.students.tabs_label')" />
    @endif

    <div class="ui-panel">
        <h2 class="mt-0 mb-1 text-[18px]">{{ $sectionLabels[$current] }}</h2>
        <p class="mt-0 mb-4 text-muted">{{ $intro }}</p>

        @php($submit = $recordId === null && $current !== 'review' ? 'next' : 'save')
        <x-ui::form :submit="$submit" :submit-label="match (true) { $recordId !== null => __('ui.form.save'), $current === 'review' => __('people.students.review_save'), default => __('people.students.next') }">
            @if ($current === 'questionnaire')
                @include('people::livewire.student-record.questionnaire', ['parts' => $questionnaireParts, 'details' => $detailFields, 'editable' => true, 'skippable' => $recordId === null, 'closable' => $recordId !== null])
            @else
                @include('people::livewire.student-record.'.$current, ['editing' => $recordId !== null])
            @endif
            @if ($recordId === null && $step > 0)
                <x-slot:secondary>
                    <button type="button" class="ui-btn" wire:click="back">{{ __('people.students.previous') }}</button>
                </x-slot:secondary>
            @endif
        </x-ui::form>
    </div>

    @if ($removal !== null)
        <x-ui::confirm-dialog :message="__('people.students.remove_confirm', ['name' => $removal['name'], 'student' => $removal['student']])"
            :warning="collect([
                $removal['last'] ? __('people.students.remove_last') : null,
                $removal['primary'] ? __('people.students.remove_primary') : null,
                $removal['others'] !== '' ? __('people.students.remove_others', ['names' => $removal['others']]) : null,
            ])->filter()->implode(' ') ?: null"
            reason :max-reason="255" danger confirm="removeParent" cancel="stopAsking" :confirm-label="__('people.students.remove_parent')" />
    @endif

    @if ($changing !== null)
        <x-ui::confirm-dialog :message="__('people.students.change_confirm', ['name' => $changing['name']])"
            :warning="__('people.students.change_hint', ['name' => $changing['name']])"
            reason :max-reason="255" danger confirm="confirmDifferent" cancel="cancelChange" :confirm-label="__('people.students.change_different')">
            <button type="button" class="ui-btn ui-btn-primary self-start" wire:click="confirmCorrection">{{ __('people.students.change_correction') }}</button>
        </x-ui::confirm-dialog>
    @endif

    @if ($reuseQuestion !== null)
        <x-ui::confirm-dialog :message="__('people.students.reuse_confirm', ['name' => $reuseQuestion['name']])"
            :warning="__('people.students.reuse_hint', ['slot' => $slotLabels[$reuseQuestion['slot']] ?? ''])"
            confirm="confirmReuse" cancel="cancelReuse" :confirm-label="__('people.students.reuse_yes')" />
    @endif
</div>
