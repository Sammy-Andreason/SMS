{{--
    The Website start page. On ($on): says so and links the website's screens; holding nothing yet ($empty), it
    offers the starting content. Switched off by the school admin ($switchedOff): a note. Never switched: the button
    that switches it on (which loads the starting content too).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('website.eyebrow')" :title="__('website.start.title')" :subtitle="__('website.start.subtitle')" />

    <x-ui::flash />

    <section class="ui-panel flex flex-col gap-3">
        @if ($on)
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="m-0 text-[18px]">{{ __('website.start.on_title') }}</h2>
                <span class="ui-pill ui-pill-good">{{ __('website.start.on') }}</span>
            </div>
            <p class="m-0 text-muted">{{ __('website.start.on_intro') }}</p>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('website.posts', ['school' => app(\App\Platform\Tenancy\CurrentSchool::class)->require()]) }}" class="ui-btn">{{ __('website.nav.posts') }}</a>
                <a href="{{ route('website.events', ['school' => app(\App\Platform\Tenancy\CurrentSchool::class)->require()]) }}" class="ui-btn">{{ __('website.nav.events') }}</a>
            </div>
            @if ($empty)
                <p class="m-0">{{ __('website.start.load_intro') }}</p>
                <div><button type="button" class="ui-btn ui-btn-primary" wire:click="load">{{ __('website.start.load') }}</button></div>
            @endif
        @elseif ($switchedOff)
            <p class="ui-note ui-note-warn m-0">{{ __('website.start.off_hint') }}</p>
        @else
            <p class="m-0">{{ __('website.start.intro') }}</p>
            <div><button type="button" class="ui-btn ui-btn-primary" wire:click="save">{{ __('website.start.switch_on') }}</button></div>
        @endif
        @error('formError')
            <p class="ui-note ui-note-warn m-0" role="alert">{{ $message }}</p>
        @enderror
    </section>
</div>
