{{--
    The pages whose text staff edit ($pages in the site's order, $school): each page's name, its state and a link to
    its form.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('website.eyebrow')" :title="__('website.pages.title')" :subtitle="__('website.pages.intro')" />

    <x-ui::flash />

    <ul class="ui-panel m-0 flex list-none flex-col gap-2 p-3">
        @foreach ($pages as $page)
            <li class="flex flex-wrap items-center gap-3 rounded-ui border border-line p-3" wire:key="page-{{ $page->id }}">
                <div class="flex min-w-[220px] flex-1 flex-col">
                    <a href="{{ route('website.pages.edit', ['school' => $school, 'page' => $page]) }}" class="font-semibold">{{ $page->key->label() }}</a>
                    <span class="ui-hint">{{ $page->key->description() }}</span>
                </div>
                <span @class(['ui-pill', 'ui-pill-good' => $page->isPublished() && $page->draft === null, 'ui-pill-warn' => $page->draft !== null])>{{ \App\Modules\Website\Livewire\Pages\Form::status($page) }}</span>
            </li>
        @endforeach
    </ul>
</div>
