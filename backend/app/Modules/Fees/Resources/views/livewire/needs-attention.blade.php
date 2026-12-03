{{--
    Needs attention (Livewire\NeedsAttention\*): a tab per kind of row ($kinds, $labels with each count, $urls; $tab the
    one shown, $about what it lists), each a kit table ($table) whose rows carry their actions; on the advance tab,
    Apply all ($applyAll).
--}}
<div class="flex flex-col gap-5">
    <x-ui::setup-list :eyebrow="__('fees.attention.eyebrow')" :title="__('fees.attention.title')" :subtitle="__('fees.attention.intro')" :table="$table">
        <x-slot:tabs>
            <x-ui::tabs :tabs="$kinds" :current="$tab" :label="__('fees.attention.tabs.label')" :labels="$labels" :urls="$urls" />
            <p class="m-0 text-muted">{{ $about }}</p>
            @if ($applyAll)
                <div class="flex flex-wrap items-end gap-2">
                    <span class="flex-1"></span>
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="applyAllAdvance">{{ __('fees.attention.apply_all') }}</button>
                </div>
            @endif
        </x-slot:tabs>
    </x-ui::setup-list>
</div>
