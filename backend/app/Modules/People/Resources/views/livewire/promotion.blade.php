{{-- The promotion, in steps: years, sections, map, exceptions, confirm, then the outcome. $current is the step open. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="__('people.promotion.title')" :subtitle="__('people.promotion.intro')" />

    <ol class="m-0 flex list-none flex-wrap gap-1 p-0" aria-label="{{ __('people.students.steps_label') }}">
        @foreach ($steps as $index => $key)
            <li @class(['rounded-full border px-3 py-1 text-[13px] font-semibold', 'border-accent bg-accent text-white' => $index === $step, 'border-line text-ink' => $index < $step, 'border-line text-muted opacity-60' => $index > $step])
                @if ($index === $step) aria-current="step" @endif>
                {{ $index + 1 }}. {{ $stepLabels[$key] }}
            </li>
        @endforeach
    </ol>

    <div class="ui-panel">
        <h2 class="mt-0 mb-1 text-[18px]">{{ $stepLabels[$current] }}</h2>
        <p class="mt-0 mb-4 text-muted">{{ $stepIntro }}</p>

        @if ($current === 'done')
            <div class="flex flex-col gap-4">
                <p class="ui-note ui-note-good m-0" role="status">{{ trans_choice('people.promotion.done', $outcome['count'] ?? 0) }}</p>
                @if ($feesNote)
                    <p class="ui-note m-0">{{ __('people.promotion.done_fees') }}</p>
                @endif
                @include('people::livewire.promotion-lists', ['skipped' => $outcome['skipped'] ?? [], 'kept' => $outcome['kept'] ?? []])
            </div>
        @else
            <x-ui::form :submit="$current === 'confirm' ? 'save' : 'next'"
                :submit-label="$current === 'confirm' ? trans_choice('people.promotion.run', $preview['count'] ?? 0) : __('people.students.next')">
                @if ($current === 'years')
                    <x-ui::field.select name="fromYear" :label="__('people.promotion.from_year')" :options="$fromYears" required live />
                    <x-ui::field.select name="toYear" :label="__('people.promotion.to_year')" :options="$toYears" required live />
                    <x-ui::field.date name="joinOn" :label="__('people.promotion.on')" :hint="__('people.promotion.on_hint')" required />
                @elseif ($current === 'sections')
                    <div class="flex flex-col gap-3 md:col-span-2">
                        <p class="m-0">{{ trans_choice('people.promotion.sections_next', count($toSections)) }}</p>
                        @if ($toSections !== [])
                            <p class="m-0 text-muted">{{ implode(', ', $toSections) }}</p>
                        @endif
                        @if ($copied !== null)
                            <p class="ui-note m-0" role="status">{{ trans_choice('people.promotion.copied', $copied) }}</p>
                        @endif
                        <div>
                            <button type="button" class="ui-btn" wire:click="copySections">{{ __('people.promotion.copy') }}</button>
                        </div>
                    </div>
                @elseif ($current === 'map')
                    @forelse ($fromSections as $sectionId => $label)
                        <x-ui::field.select :name="'map.'.$sectionId" :label="$label" :options="$toSections" :placeholder="__('people.promotion.not_promoted')" wire:key="map-{{ $sectionId }}" />
                    @empty
                        <p class="m-0 text-muted md:col-span-2">{{ __('people.promotion.no_sections') }}</p>
                    @endforelse
                    @error('map')
                        <p class="ui-note ui-note-bad m-0 md:col-span-2" role="alert">{{ $message }}</p>
                    @enderror
                @elseif ($current === 'exceptions')
                    @if ($candidates === [])
                        <p class="m-0 text-muted md:col-span-2">{{ __('people.promotion.no_candidates') }}</p>
                    @else
                        <x-ui::field.checkboxes name="except" :label="__('people.promotion.except')" :options="$candidates" :hint="__('people.promotion.except_hint')" columns />
                    @endif
                @elseif ($current === 'confirm')
                    <div class="flex flex-col gap-4 md:col-span-2">
                        @if ($preview === null)
                            <p class="ui-note ui-note-bad m-0">{{ __('people.promotion.check_again') }}</p>
                        @else
                            <p class="ui-note ui-note-warn m-0">{{ trans_choice('people.promotion.confirm_count', $preview['count']) }}</p>
                            @include('people::livewire.promotion-lists', ['skipped' => $preview['skipped'], 'kept' => $preview['kept']])
                        @endif
                    </div>
                @endif
                @if ($current !== 'years')
                    {{-- A refusal of the first step's fields, met again later (the run checks everything again). --}}
                    @foreach (['fromYear', 'toYear', 'joinOn'] as $field)
                        @error($field)
                            <p class="ui-note ui-note-bad m-0 md:col-span-2" role="alert">{{ $message }}</p>
                        @enderror
                    @endforeach
                @endif
                @if ($step > 0)
                    <x-slot:secondary>
                        <button type="button" class="ui-btn" wire:click="back">{{ __('people.students.previous') }}</button>
                    </x-slot:secondary>
                @endif
            </x-ui::form>
        @endif
    </div>
</div>
