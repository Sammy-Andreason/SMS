{{--
    A website event ($heading, the page heading; $types, $panelPhotos for the photo panel partial, $siteUrl the event on the site once
    published, $previewUrl its staff preview once saved, $backUrl). The event's own fields first; once saved, its photo
    panel (upload several, describe, move, cover, delete) and its write-up.
--}}
<x-ui::form-page :eyebrow="__('website.eyebrow')" :title="$heading" :back-url="$backUrl" :back-label="__('website.events.back')">
    @if ($siteUrl !== null || $previewUrl !== null)
        <div class="mb-4 flex flex-wrap gap-2">
            @if ($siteUrl !== null)
                <a href="{{ $siteUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.events.view_on_site') }}</a>
            @endif
            @if ($previewUrl !== null)
                <a href="{{ $previewUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.events.preview') }}</a>
            @endif
        </div>
    @endif
    <x-ui::flash class="mb-4" />

    <x-ui::form submit="save" :submit-label="$recordId === null ? __('website.events.add') : __('ui.form.save')">
        <x-ui::field.text name="title" :label="__('website.events.title')" maxlength="150" required full />
        <x-ui::field.date name="startsOn" :label="__('website.events.starts_on')" required />
        <x-ui::field.date name="endsOn" :label="__('website.events.ends_on')" :hint="__('website.events.ends_on_hint')" />
        <x-ui::field.input type="time" name="startsAt" :label="__('website.events.starts_at')" :hint="__('website.events.starts_at_hint')" />
        <x-ui::field.select name="type" :label="__('website.events.type')" :options="$types" :placeholder="false" required />
        <x-ui::field.text name="place" :label="__('website.events.place')" :hint="__('website.events.place_hint')" maxlength="150" full />
        <x-ui::field.textarea name="note" :label="__('website.events.note')" :hint="__('website.events.note_hint')" maxlength="300" rows="2" />
    </x-ui::form>

    @if ($recordId !== null)
        @include('website::livewire.partials.photo-panel', ['intro' => __('website.events.photos_intro'), 'altHint' => __('website.events.photo_alt_hint')])

        <section class="mt-6 flex flex-col gap-4 border-t border-line pt-6" aria-labelledby="event-write-up-head">
            <div>
                <h2 id="event-write-up-head" class="m-0 text-[15px] font-semibold">{{ __('website.events.write_up_head') }}</h2>
                <p class="ui-hint m-0">{{ __('website.events.write_up_intro') }}</p>
            </div>
            <x-ui::form submit="saveWriteUp" :submit-label="__('website.events.write_up_save')">
                <x-ui::field.textarea name="writeUp" :label="__('website.events.write_up')" :hint="__('website.text.hint')" rows="8" />
            </x-ui::form>
        </section>
    @endif
</x-ui::form-page>
