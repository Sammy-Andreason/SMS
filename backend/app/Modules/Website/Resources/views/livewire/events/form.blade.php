{{--
    A website event ($title, $types, $eventPhotos each ['photo' => WebsitePhoto, 'url' => its private preview link],
    $siteUrl the event on the site once published, $previewUrl its staff preview once saved, $backUrl). The event's own
    fields first; once saved, its photo panel (upload several, describe, move, cover, delete) and its write-up.
--}}
<x-ui::form-page :eyebrow="__('website.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('website.events.back')">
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
        <section class="mt-6 flex flex-col gap-4 border-t border-line pt-6" aria-labelledby="event-photos-head">
            <div>
                <h2 id="event-photos-head" class="m-0 text-[15px] font-semibold">{{ __('website.events.photos_head') }}</h2>
                <p class="ui-hint m-0">{{ __('website.events.photos_intro') }}</p>
            </div>

            <x-ui::form submit="uploadPhotos" :submit-label="__('website.events.upload')">
                <x-ui::field.upload wire:model="photos" :label="__('website.events.photos')" :hint="__('website.events.photos_hint')" accept="image/jpeg,image/png,image/webp" multiple full />
                <x-ui::field.text name="photoAlt" :label="__('website.events.photo_alt')" :hint="__('website.events.photo_alt_hint')" maxlength="255" full />
            </x-ui::form>

            @error('photoError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror
            @if ($eventPhotos === [])
                <p class="ui-hint m-0">{{ __('website.events.no_photos') }}</p>
            @else
                <ul class="m-0 flex list-none flex-col gap-3 p-0">
                    @foreach ($eventPhotos as $index => ['photo' => $photo, 'url' => $url])
                        <li class="flex flex-wrap items-start gap-3 rounded-ui border border-line p-3" wire:key="photo-{{ $photo->id }}">
                            <img src="{{ $url }}" alt="{{ $photo->alt }}" class="h-20 w-28 rounded-ui border border-line object-cover">
                            <div class="flex min-w-[220px] flex-1 flex-col gap-2">
                                <label class="ui-label" for="photo-alt-{{ $photo->id }}">{{ __('website.events.photo_alt') }}</label>
                                <input id="photo-alt-{{ $photo->id }}" type="text" class="ui-input" maxlength="255" wire:model="photoText.{{ $photo->id }}.alt"
                                    @error("photoText.{$photo->id}.alt") aria-invalid="true" @enderror>
                                @error("photoText.{$photo->id}.alt")<span class="ui-error" role="alert">{{ $message }}</span>@enderror
                                <label class="ui-label" for="photo-caption-{{ $photo->id }}">{{ __('website.events.photo_caption') }}</label>
                                <input id="photo-caption-{{ $photo->id }}" type="text" class="ui-input" maxlength="500" wire:model="photoText.{{ $photo->id }}.caption"
                                    @error("photoText.{$photo->id}.caption") aria-invalid="true" @enderror>
                                @error("photoText.{$photo->id}.caption")<span class="ui-error" role="alert">{{ $message }}</span>@enderror
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($photo->is_cover)
                                    <span class="ui-pill ui-pill-good">{{ __('website.events.cover') }}</span>
                                @else
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="setCover('{{ $photo->id }}')">{{ __('website.events.make_cover') }}</button>
                                @endif
                                <button type="button" class="ui-btn ui-btn-sm" wire:click="savePhoto('{{ $photo->id }}')">{{ __('website.events.photo_save') }}</button>
                                @if ($index > 0)
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="movePhoto('{{ $photo->id }}', 'up')" aria-label="{{ __('website.events.move_up', ['n' => $index + 1]) }}">{{ __('website.events.up') }}</button>
                                @endif
                                @if ($index < count($eventPhotos) - 1)
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="movePhoto('{{ $photo->id }}', 'down')" aria-label="{{ __('website.events.move_down', ['n' => $index + 1]) }}">{{ __('website.events.down') }}</button>
                                @endif
                                <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askDeletePhoto('{{ $photo->id }}')">{{ __('website.events.photo_delete') }}</button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="mt-6 flex flex-col gap-4 border-t border-line pt-6" aria-labelledby="event-write-up-head">
            <div>
                <h2 id="event-write-up-head" class="m-0 text-[15px] font-semibold">{{ __('website.events.write_up_head') }}</h2>
                <p class="ui-hint m-0">{{ __('website.events.write_up_intro') }}</p>
            </div>
            <x-ui::form submit="saveWriteUp" :submit-label="__('website.events.write_up_save')">
                <x-ui::field.textarea name="writeUp" :label="__('website.events.write_up')" :hint="__('website.text.hint')" rows="8" />
            </x-ui::form>
        </section>

        @if ($deletingPhotoId !== null)
            <x-ui::confirm-dialog :message="__('website.events.photo_delete_confirm')" danger confirm="deletePhoto" cancel="cancelDeletePhoto" :confirm-label="__('website.events.photo_delete')" />
        @endif
    @endif
</x-ui::form-page>
