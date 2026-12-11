{{--
    One gallery album ($title, $albumPhotos each ['photo' => WebsitePhoto, 'url' => its private preview link], $siteUrl
    the gallery on the site, $backUrl): its name, then its photo panel (upload several, describe, move, cover, delete).
--}}
<x-ui::form-page :eyebrow="__('website.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('website.gallery.back')">
    <div class="mb-4 flex flex-wrap gap-2">
        <a href="{{ $siteUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.gallery.view_on_site') }}</a>
    </div>
    <x-ui::flash class="mb-4" />

    <x-ui::form submit="save" :submit-label="__('ui.form.save')">
        <x-ui::field.text name="name" :label="__('website.gallery.name')" :hint="__('website.gallery.name_hint')" maxlength="100" required full />
    </x-ui::form>

    <section class="mt-6 flex flex-col gap-4 border-t border-line pt-6" aria-labelledby="album-photos-head">
        <div>
            <h2 id="album-photos-head" class="m-0 text-[15px] font-semibold">{{ __('website.gallery.photos_head') }}</h2>
            <p class="ui-hint m-0">{{ __('website.gallery.photos_intro') }}</p>
        </div>

        <x-ui::form submit="uploadPhotos" :submit-label="__('website.gallery.upload')">
            <x-ui::field.upload wire:model="photos" :label="__('website.gallery.photos')" :hint="__('website.gallery.photos_hint')" accept="image/jpeg,image/png,image/webp" multiple full />
            <x-ui::field.text name="photoAlt" :label="__('website.gallery.photo_alt')" :hint="__('website.gallery.photo_alt_hint')" maxlength="255" full />
        </x-ui::form>

        @error('photoError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror
        @if ($albumPhotos === [])
            <p class="ui-hint m-0">{{ __('website.gallery.no_photos') }}</p>
        @else
            <ul class="m-0 flex list-none flex-col gap-3 p-0">
                @foreach ($albumPhotos as $index => ['photo' => $photo, 'url' => $url])
                    <li class="flex flex-wrap items-start gap-3 rounded-ui border border-line p-3" wire:key="photo-{{ $photo->id }}">
                        <img src="{{ $url }}" alt="{{ $photo->alt }}" class="h-20 w-28 rounded-ui border border-line object-cover">
                        <div class="flex min-w-[220px] flex-1 flex-col gap-2">
                            <label class="ui-label" for="photo-alt-{{ $photo->id }}">{{ __('website.gallery.photo_alt') }}</label>
                            <input id="photo-alt-{{ $photo->id }}" type="text" class="ui-input" maxlength="255" wire:model="photoText.{{ $photo->id }}.alt"
                                @error("photoText.{$photo->id}.alt") aria-invalid="true" @enderror>
                            @error("photoText.{$photo->id}.alt")<span class="ui-error" role="alert">{{ $message }}</span>@enderror
                            <label class="ui-label" for="photo-caption-{{ $photo->id }}">{{ __('website.gallery.photo_caption') }}</label>
                            <input id="photo-caption-{{ $photo->id }}" type="text" class="ui-input" maxlength="500" wire:model="photoText.{{ $photo->id }}.caption"
                                @error("photoText.{$photo->id}.caption") aria-invalid="true" @enderror>
                            @error("photoText.{$photo->id}.caption")<span class="ui-error" role="alert">{{ $message }}</span>@enderror
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($photo->is_cover)
                                <span class="ui-pill ui-pill-good">{{ __('website.gallery.cover') }}</span>
                            @else
                                <button type="button" class="ui-btn ui-btn-sm" wire:click="setCover('{{ $photo->id }}')">{{ __('website.gallery.make_cover') }}</button>
                            @endif
                            <button type="button" class="ui-btn ui-btn-sm" wire:click="savePhoto('{{ $photo->id }}')">{{ __('website.gallery.photo_save') }}</button>
                            @if ($index > 0)
                                <button type="button" class="ui-btn ui-btn-sm" wire:click="movePhoto('{{ $photo->id }}', 'up')" aria-label="{{ __('website.gallery.move_photo_up', ['n' => $index + 1]) }}">{{ __('website.gallery.up') }}</button>
                            @endif
                            @if ($index < count($albumPhotos) - 1)
                                <button type="button" class="ui-btn ui-btn-sm" wire:click="movePhoto('{{ $photo->id }}', 'down')" aria-label="{{ __('website.gallery.move_photo_down', ['n' => $index + 1]) }}">{{ __('website.gallery.down') }}</button>
                            @endif
                            <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askDeletePhoto('{{ $photo->id }}')">{{ __('website.gallery.photo_delete') }}</button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($deletingPhotoId !== null)
        <x-ui::confirm-dialog :message="__('website.gallery.photo_delete_confirm')" danger confirm="deletePhoto" cancel="cancelDeletePhoto" :confirm-label="__('website.gallery.photo_delete')" />
    @endif
</x-ui::form-page>
