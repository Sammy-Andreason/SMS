{{--
    One gallery album ($title, $panelPhotos for the photo panel partial, $siteUrl the gallery on the site, $backUrl): its
    name, then its photo panel (upload several, describe, move, cover, delete).
--}}
<x-ui::form-page :eyebrow="__('website.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('website.gallery.back')">
    <div class="mb-4 flex flex-wrap gap-2">
        <a href="{{ $siteUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.gallery.view_on_site') }}</a>
    </div>
    <x-ui::flash class="mb-4" />

    <x-ui::form submit="save" :submit-label="__('ui.form.save')">
        <x-ui::field.text name="name" :label="__('website.gallery.name')" :hint="__('website.gallery.name_hint')" maxlength="100" required full />
    </x-ui::form>

    @include('website::livewire.partials.photo-panel', ['intro' => __('website.gallery.photos_intro'), 'altHint' => __('website.gallery.photo_alt_hint')])
</x-ui::form-page>
