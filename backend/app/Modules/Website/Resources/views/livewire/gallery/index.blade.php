{{--
    The gallery's albums ($albums in the site's order, each with photos_count; $deleting the album whose delete is
    being confirmed; $siteUrl the gallery on the site; $school): an add form, then the list with Up, Down and Delete.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('website.eyebrow')" :title="__('website.gallery.title')" :subtitle="__('website.gallery.intro')">
        <x-slot:actions>
            <a href="{{ $siteUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.gallery.view_on_site') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('website.gallery.add')">
            <x-ui::field.text name="name" :label="__('website.gallery.name')" :hint="__('website.gallery.name_hint')" maxlength="100" required full />
        </x-ui::form>
    </div>

    @error('albumError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($albums->isEmpty())
        <x-ui::empty-state :title="__('website.gallery.none')" :body="__('website.gallery.none_body')" />
    @else
        <ul class="ui-panel m-0 flex list-none flex-col gap-2 p-3">
            @foreach ($albums as $index => $album)
                <li class="flex flex-wrap items-center gap-3 rounded-ui border border-line p-3" wire:key="album-{{ $album->id }}">
                    <div class="flex min-w-[220px] flex-1 flex-col">
                        <a href="{{ route('website.gallery.album', ['school' => $school, 'album' => $album]) }}" class="font-semibold">{{ $album->name }}</a>
                        <span class="ui-hint">{{ trans_choice('website.gallery.photo_count', (int) $album->photos_count, ['count' => (int) $album->photos_count]) }}</span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($index > 0)
                            <button type="button" class="ui-btn ui-btn-sm" wire:click="moveAlbum('{{ $album->id }}', 'up')" aria-label="{{ __('website.gallery.move_up', ['name' => $album->name]) }}">{{ __('website.gallery.up') }}</button>
                        @endif
                        @if ($index < $albums->count() - 1)
                            <button type="button" class="ui-btn ui-btn-sm" wire:click="moveAlbum('{{ $album->id }}', 'down')" aria-label="{{ __('website.gallery.move_down', ['name' => $album->name]) }}">{{ __('website.gallery.down') }}</button>
                        @endif
                        <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askDeleteAlbum('{{ $album->id }}')">{{ __('website.gallery.delete') }}</button>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($deleting !== null)
        <x-ui::confirm-dialog :message="__('website.gallery.delete_confirm', ['name' => $deleting->name])" danger confirm="deleteAlbum" cancel="cancelDeleteAlbum" :confirm-label="__('website.gallery.delete')" />
    @endif
</div>
