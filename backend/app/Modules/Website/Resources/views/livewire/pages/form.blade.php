{{--
    One page's text as boxes ($title; $sections, each a heading and its entries: a box, or a list with its items'
    boxes; $photos each photo box's thumbnail; $targets the button targets; $status, $hasDraft; $siteUrl the page on
    the site once published; $previewUrl its staff preview; $backUrl). Save draft submits; Publish and Discard are
    beside it.
--}}
<x-ui::form-page :eyebrow="__('website.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('website.pages.back')">
    <div class="mb-4 flex flex-wrap items-center gap-2">
        <span @class(['ui-pill', 'ui-pill-warn' => $hasDraft])>{{ $status }}</span>
        @if ($siteUrl !== null)
            <a href="{{ $siteUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.pages.view_on_site') }}</a>
        @endif
        <a href="{{ $previewUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.pages.preview') }}</a>
        <span class="ui-hint">{{ __('website.pages.preview_hint') }}</span>
    </div>
    <x-ui::flash class="mb-4" />

    <x-ui::form submit="saveDraft" :submit-label="__('website.pages.save_draft')">
        @foreach ($sections as $section)
            <h2 class="m-0 border-t border-line pt-4 text-[15px] font-semibold md:col-span-2">{{ $section['heading'] }}</h2>
            @foreach ($section['entries'] as $entry)
                @if ($entry['box']->kind === \App\Modules\Website\Pages\Box::LIST)
                    @php($count = count($entry['items']))
                    <fieldset class="m-0 flex flex-col gap-3 border-0 p-0 md:col-span-2" wire:key="list-{{ $entry['path'] }}">
                        <legend class="ui-label">{{ __(\App\Modules\Website\Pages\PageSchema::labelKey($entry['path'])) }}</legend>
                        @foreach ($entry['items'] as $index => $fields)
                            <div class="grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-3.5 rounded-ui border border-line p-3 md:grid-cols-2" wire:key="item-{{ $entry['path'] }}-{{ $index }}">
                                @foreach ($fields as $path => $box)
                                    @include('website::livewire.pages.box', ['path' => $path, 'box' => $box])
                                @endforeach
                                <div class="flex flex-wrap gap-2 md:col-span-2">
                                    @if ($index > 0)
                                        <button type="button" class="ui-btn ui-btn-sm" wire:click="moveItem('{{ $entry['path'] }}', {{ $index }}, 'up')" aria-label="{{ __('website.pages.move_up', ['n' => $index + 1]) }}">{{ __('website.pages.up') }}</button>
                                    @endif
                                    @if ($index < $count - 1)
                                        <button type="button" class="ui-btn ui-btn-sm" wire:click="moveItem('{{ $entry['path'] }}', {{ $index }}, 'down')" aria-label="{{ __('website.pages.move_down', ['n' => $index + 1]) }}">{{ __('website.pages.down') }}</button>
                                    @endif
                                    @if ($count > $entry['box']->min)
                                        <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="removeItem('{{ $entry['path'] }}', {{ $index }})" aria-label="{{ __('website.pages.remove_item', ['n' => $index + 1]) }}">{{ __('website.pages.remove') }}</button>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                        @if ($count < $entry['box']->max)
                            <div><button type="button" class="ui-btn ui-btn-sm" wire:click="addItem('{{ $entry['path'] }}')">{{ __('website.pages.add_item') }}</button></div>
                        @endif
                    </fieldset>
                @else
                    @include('website::livewire.pages.box', ['path' => $entry['path'], 'box' => $entry['box']])
                @endif
            @endforeach
        @endforeach

        <x-slot:secondary>
            @if ($hasDraft)
                <button type="button" class="ui-btn ui-btn-danger" wire:click="askDiscard">{{ __('website.pages.discard') }}</button>
            @endif
            <button type="button" class="ui-btn" wire:click="publish" wire:loading.attr="disabled" wire:target="publish">{{ __('website.pages.publish') }}</button>
        </x-slot:secondary>
    </x-ui::form>

    {{-- Inside the component's root element: Livewire renders nothing placed after it. --}}
    @if ($discarding)
        <x-ui::confirm-dialog :message="__('website.pages.discard_confirm')" danger confirm="discard" cancel="cancelDiscard" :confirm-label="__('website.pages.discard')" />
    @endif
</x-ui::form-page>
