{{--
    The questionnaire's parts (QuestionnaireParts::questionnaireView): the add form's step, the edit form's tab and
    the student page's tab. $editable shows every question as a field, otherwise the answered ones to read. A part
    whose state is 'closed' (health, until opened) shows only its open button: its answers are read, and the read
    recorded, only when the viewer asks. $details are the response's own fields, $skippable the add form's note.
--}}
@if ($skippable ?? false)
    <p class="ui-note m-0 md:col-span-2">{{ __('people.students.questionnaire_later') }}</p>
@endif

@if ($editable)
    @foreach ($details as $detail)
        @if ($detail['kind'] === 'date')
            <x-ui::field.date :name="$detail['name']" :label="$detail['label']" wire:key="{{ $detail['name'] }}" />
        @else
            <x-ui::field.text :name="$detail['name']" :label="$detail['label']" wire:key="{{ $detail['name'] }}" />
        @endif
    @endforeach
@elseif ($details !== [])
    <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr] md:col-span-2">
        @foreach ($details as $detail)
            <dt class="text-muted">{{ $detail['label'] }}</dt>
            <dd class="m-0 break-words">{{ $detail['shown'] }}</dd>
        @endforeach
    </dl>
@endif

@foreach ($parts as $part)
    <section class="flex flex-col gap-3 border-t border-line pt-3 md:col-span-2" wire:key="questionnaire-part-{{ $part['key'] }}"
        aria-labelledby="questionnaire-part-{{ $part['key'] }}">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 id="questionnaire-part-{{ $part['key'] }}" class="m-0 text-[16px]">{{ $part['label'] }}</h3>
            @if ($part['key'] === 'health' && $part['state'] === 'open' && ($closable ?? false))
                <button type="button" class="ui-btn ui-btn-sm" wire:click="closeHealth">{{ __('people.questionnaire.hide_health') }}</button>
            @endif
        </div>

        @if ($part['state'] === 'closed')
            <p class="m-0 text-muted">{{ __('people.questionnaire.health_closed') }}</p>
            <div>
                <button type="button" class="ui-btn" wire:click="openHealth">{{ __('people.questionnaire.show_health') }}</button>
            </div>
        @elseif ($part['sections'] === [])
            <p class="m-0 text-muted">{{ __('people.students.nothing_recorded') }}</p>
        @else
            @foreach ($part['sections'] as $section)
                <div class="flex flex-col gap-3">
                    <h4 class="m-0 text-[14.5px]">{{ $section['label'] }}</h4>
                    @if ($editable)
                        @foreach ($section['questions'] as $question)
                            <div wire:key="{{ $question['name'] }}" class="flex flex-col">
                                @if ($question['kind'] === 'choice')
                                    <x-ui::field.select :name="$question['name']" :label="$question['label']" :options="$question['options']" full />
                                @elseif ($question['kind'] === 'multi')
                                    <x-ui::field.checkboxes :name="$question['name']" :label="$question['label']" :options="$question['options']" columns />
                                @else
                                    <x-ui::field.textarea :name="$question['name']" :label="$question['label']" />
                                @endif
                            </div>
                        @endforeach
                    @else
                        <dl class="m-0 grid gap-x-4 gap-y-1.5">
                            @foreach ($section['questions'] as $question)
                                <dt class="text-muted">{{ $question['label'] }}</dt>
                                <dd class="m-0 mb-1 break-words whitespace-pre-line">{{ $question['shown'] }}</dd>
                            @endforeach
                        </dl>
                    @endif
                </div>
            @endforeach
        @endif
    </section>
@endforeach
