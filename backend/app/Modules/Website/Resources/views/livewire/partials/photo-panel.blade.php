{{--
    The photo panel of an album's screen and an event's form (Livewire\PhotoPanel): $panelPhotos, each ['photo' =>
    WebsitePhoto, 'url' => its private preview link], by position; $intro and $altHint, the owner's own lines. Upload
    several, describe and caption each, move, make cover, delete (confirmed). A photo that should be on the website and
    is not (public, its copies never written) is marked, with "Try again".
--}}
<section class="mt-6 flex flex-col gap-4 border-t border-line pt-6" aria-labelledby="photo-panel-head">
    <div>
        <h2 id="photo-panel-head" class="m-0 text-[15px] font-semibold">{{ __('website.photo_panel.head') }}</h2>
        <p class="ui-hint m-0">{{ $intro }}</p>
    </div>

    <x-ui::form submit="uploadPhotos" :submit-label="__('website.photo_panel.upload')">
        <x-ui::field.upload wire:model="photos" :label="__('website.photo_panel.photos')" :hint="__('website.photo_panel.photos_hint')" accept="image/jpeg,image/png,image/webp" multiple full />
        <x-ui::field.text name="photoAlt" :label="__('website.photo_panel.alt')" :hint="$altHint" maxlength="255" full />
    </x-ui::form>

    @error('photoError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror
    @if ($panelPhotos === [])
        <p class="ui-hint m-0">{{ __('website.photo_panel.none') }}</p>
    @else
        <ul class="m-0 flex list-none flex-col gap-3 p-0">
            @foreach ($panelPhotos as $index => ['photo' => $photo, 'url' => $url])
                <li class="flex flex-wrap items-start gap-3 rounded-ui border border-line p-3" wire:key="photo-{{ $photo->id }}">
                    <img src="{{ $url }}" alt="{{ $photo->alt }}" class="h-20 w-28 rounded-ui border border-line object-cover">
                    <div class="flex min-w-[220px] flex-1 flex-col gap-2">
                        <label class="ui-label" for="photo-alt-{{ $photo->id }}">{{ __('website.photo_panel.alt') }}</label>
                        <input id="photo-alt-{{ $photo->id }}" type="text" class="ui-input" maxlength="255" wire:model="photoText.{{ $photo->id }}.alt"
                            @error("photoText.{$photo->id}.alt") aria-invalid="true" @enderror>
                        @error("photoText.{$photo->id}.alt")<span class="ui-error" role="alert">{{ $message }}</span>@enderror
                        <label class="ui-label" for="photo-caption-{{ $photo->id }}">{{ __('website.photo_panel.caption') }}</label>
                        <input id="photo-caption-{{ $photo->id }}" type="text" class="ui-input" maxlength="500" wire:model="photoText.{{ $photo->id }}.caption"
                            @error("photoText.{$photo->id}.caption") aria-invalid="true" @enderror>
                        @error("photoText.{$photo->id}.caption")<span class="ui-error" role="alert">{{ $message }}</span>@enderror
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($photo->public && $photo->public_at === null)
                            <span class="ui-pill ui-pill-warn">{{ __('website.photo_panel.not_on_site') }}</span>
                            <button type="button" class="ui-btn ui-btn-sm" wire:click="retryPhoto('{{ $photo->id }}')">{{ __('website.photo_panel.retry') }}</button>
                        @endif
                        @if ($photo->is_cover)
                            <span class="ui-pill ui-pill-good">{{ __('website.photo_panel.cover') }}</span>
                        @else
                            <button type="button" class="ui-btn ui-btn-sm" wire:click="setCover('{{ $photo->id }}')">{{ __('website.photo_panel.make_cover') }}</button>
                        @endif
                        <button type="button" class="ui-btn ui-btn-sm" wire:click="savePhoto('{{ $photo->id }}')">{{ __('website.photo_panel.save') }}</button>
                        @if ($index > 0)
                            <button type="button" class="ui-btn ui-btn-sm" wire:click="movePhoto('{{ $photo->id }}', 'up')" aria-label="{{ __('website.photo_panel.move_up', ['n' => $index + 1]) }}">{{ __('website.photo_panel.up') }}</button>
                        @endif
                        @if ($index < count($panelPhotos) - 1)
                            <button type="button" class="ui-btn ui-btn-sm" wire:click="movePhoto('{{ $photo->id }}', 'down')" aria-label="{{ __('website.photo_panel.move_down', ['n' => $index + 1]) }}">{{ __('website.photo_panel.down') }}</button>
                        @endif
                        <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askDeletePhoto('{{ $photo->id }}')">{{ __('website.photo_panel.delete') }}</button>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>

@if ($deletingPhotoId !== null)
    <x-ui::confirm-dialog :message="__('website.photo_panel.delete_confirm')" danger confirm="deletePhoto" cancel="cancelDeletePhoto" :confirm-label="__('website.photo_panel.delete')" />
@endif
