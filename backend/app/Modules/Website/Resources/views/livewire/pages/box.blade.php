{{--
    One box of the page form ($path, $box: Pages\Box), by its kind, bound to `content.{path}`; a photo box shows its
    photo ($photos[$path]), a file input (`uploads.{key}`), its description and Remove; $targets for a button's target.
--}}
@php
    $label = __(\App\Modules\Website\Pages\PageSchema::labelKey($path));
    $Box = \App\Modules\Website\Pages\Box::class;
@endphp
@switch ($box->kind)
    @case ($Box::TEXT)
        <x-ui::field.textarea :name="'content.'.$path" :label="$label" :maxlength="$box->max" rows="3" />
        @break
    @case ($Box::SAFE)
        <x-ui::field.textarea :name="'content.'.$path.'.source'" :label="$label" :hint="__('website.text.hint')" :maxlength="$box->max" rows="6" />
        @break
    @case ($Box::INTERNAL)
        <x-ui::field.select :name="'content.'.$path" :label="$label" :options="$targets" :placeholder="false" />
        @break
    @case ($Box::FLAG)
        <x-ui::field.toggle :name="'content.'.$path" :label="$label" />
        @break
    @case ($Box::PHOTO)
        @php($photo = $photos[$path] ?? null)
        <div class="flex flex-col gap-2 rounded-ui border border-line p-3 md:col-span-2" wire:key="photo-{{ $path }}">
            <span class="ui-label">{{ $label }}</span>
            @if ($photo !== null)
                <div class="flex flex-wrap items-center gap-2">
                    <img src="{{ $photo['url'] }}" alt="{{ $photo['alt'] }}" class="h-20 w-28 rounded-ui border border-line object-cover">
                    @if ($photo['stuck'])
                        <span class="ui-pill ui-pill-warn">{{ __('website.photo_panel.not_on_site') }}</span>
                        <button type="button" class="ui-btn ui-btn-sm" wire:click="retryPhoto('{{ $path }}')">{{ __('website.photo_panel.retry') }}</button>
                    @endif
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="removePhoto('{{ $path }}')">{{ __('website.pages.remove_photo') }}</button>
                </div>
            @endif
            <x-ui::field.upload wire:model="uploads.{{ \App\Modules\Website\Livewire\Pages\Form::uploadKey($path) }}" :label="$photo === null ? __('website.pages.choose_photo') : __('website.pages.replace_photo')" :hint="__('website.pages.photo_hint')" accept="image/jpeg,image/png,image/webp" full />
            <x-ui::field.text :name="'content.'.$path.'.alt'" :label="__('website.pages.photo_alt')" :hint="__('website.pages.photo_alt_hint')" maxlength="255" full />
        </div>
        @break
    @default
        <x-ui::field.text :name="'content.'.$path" :label="$label" :maxlength="$box->max > 0 ? $box->max : null" :full="$box->max > 80" />
@endswitch
