{{--
    The Website start page. On ($on): says so and links the website's screens; holding nothing yet ($empty), it
    offers the starting content to the school it belongs to ($starting, WR100) and tells any other school its website
    starts empty. Switched off by the school admin ($switchedOff): a note. Never switched: the button that switches it
    on (which loads the starting content too, for that school only).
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
            @if ($empty && $starting)
                <p class="m-0">{{ __('website.start.load_intro') }}</p>
                <div><button type="button" class="ui-btn ui-btn-primary" wire:click="load">{{ __('website.start.load') }}</button></div>
            @elseif ($empty)
                <p class="m-0">{{ __('website.start.empty_intro') }}</p>
            @endif
        @elseif ($switchedOff)
            <p class="ui-note ui-note-warn m-0">{{ __('website.start.off_hint') }}</p>
        @else
            <p class="m-0">{{ $starting ? __('website.start.intro') : __('website.start.intro_empty') }}</p>
            <div><button type="button" class="ui-btn ui-btn-primary" wire:click="save">{{ __('website.start.switch_on') }}</button></div>
        @endif
        @error('formError')
            <p class="ui-note ui-note-warn m-0" role="alert">{{ $message }}</p>
        @enderror
    </section>
</div>
