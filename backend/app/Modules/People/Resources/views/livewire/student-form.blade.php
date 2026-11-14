{{--
    Add a student (the paper form's steps, checked one by one, saved at the end) or edit one (the same sections as
    tabs, each saved on its own). $current is the step or tab open; the sections are in student-record/*.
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
        <nav class="flex flex-wrap gap-1 border-b border-line" aria-label="{{ __('people.students.tabs_label') }}">
            @foreach ($tabs as $key)
                <button type="button" wire:click="$set('tab', @js($key))"
                    @class(['-mb-px border-b-2 px-3 py-2 text-[13.5px] font-semibold', 'border-accent text-accent' => $current === $key, 'border-transparent text-muted hover:text-ink' => $current !== $key])
                    @if ($current === $key) aria-current="page" @endif>{{ $sectionLabels[$key] }}</button>
            @endforeach
        </nav>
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

    @if ($reuseQuestion !== null)
        <x-ui::confirm-dialog :message="__('people.students.reuse_confirm', ['name' => $reuseQuestion['name']])"
            :warning="__('people.students.reuse_hint', ['slot' => $slotLabels[$reuseQuestion['slot']] ?? ''])"
            confirm="confirmReuse" cancel="cancelReuse" :confirm-label="__('people.students.reuse_yes')" />
    @endif
</div>
