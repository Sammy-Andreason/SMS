{{-- Modules: each switchable module ($modules: key, name, on, and the names of those it requires) with its switch. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('settings.eyebrow')" :title="__('settings.modules.title')" :subtitle="__('settings.modules.subtitle')" />

    <x-ui::tabs :tabs="$tabs['tabs']" :labels="$tabs['labels']" :urls="$tabs['urls']" current="modules" :label="__('settings.tabs.label')" />

    <x-ui::flash />

    @error('formError')
        <div class="ui-note ui-note-bad m-0 flex flex-col gap-1" role="alert">
            <p class="m-0">{{ $message }}</p>
            {{-- Who sets the module up the first time, or the link to that page for a viewer who may open it. --}}
            @if ($setupHelp !== null && $setupHelp['url'] !== null)
                <p class="m-0"><a href="{{ $setupHelp['url'] }}" class="underline">{{ $setupHelp['text'] }}</a></p>
            @elseif ($setupHelp !== null)
                <p class="m-0">{{ $setupHelp['text'] }}</p>
            @endif
        </div>
    @enderror

    <section class="ui-panel flex flex-col gap-3" aria-label="{{ __('settings.modules.title') }}">
        @forelse ($modules as $module)
            <article class="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-3 first:border-t-0 first:pt-0" wire:key="module-{{ $module['key'] }}">
                <div class="flex flex-col gap-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="m-0 text-[15px]">{{ $module['name'] }}</h2>
                        <span @class(['ui-pill', $module['on'] ? 'ui-pill-good' : 'ui-pill-mute'])>{{ __($module['on'] ? 'settings.modules.on' : 'settings.modules.off') }}</span>
                    </div>
                    @if ($module['requires'] !== '')
                        <p class="m-0 text-[13px] text-muted">{{ __('settings.modules.needs', ['modules' => $module['requires']]) }}</p>
                    @endif
                </div>
                @if ($module['on'])
                    <button type="button" class="ui-btn ui-btn-sm" wire:click="switch(@js($module['key']), false)">{{ __('settings.modules.switch_off') }}</button>
                @else
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-primary" wire:click="switch(@js($module['key']), true)">{{ __('settings.modules.switch_on') }}</button>
                @endif
            </article>
        @empty
            <x-ui::empty-state :title="__('settings.modules.none_title')" :body="__('settings.modules.none_body')" />
        @endforelse
    </section>
</div>
