{{-- The school's home: the cards of the modules on that the viewer may see (HomeCards), each its counts or its note in
     words, or a placeholder while none (for a facilitator, $facilitator, that their screens are in the phone app). --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ui.home.eyebrow')" :title="$school->name" :subtitle="__('ui.home.subtitle')" />
    @if ($cards === [] && $facilitator)
        <x-ui::empty-state :title="__('ui.home.facilitator_title')" :body="__('ui.home.facilitator_body')" />
    @elseif ($cards === [])
        <x-ui::empty-state :title="__('ui.home.empty_title')" :body="__('ui.home.empty_body')" />
    @else
        <div class="grid gap-4 md:grid-cols-2">
            @foreach ($cards as $card)
                <section class="ui-panel flex flex-col gap-2" aria-label="{{ $card['title'] }}">
                    <h2 class="m-0 text-[18px]">{{ $card['title'] }}</h2>
                    @if ($card['note'] !== null)
                        <p class="m-0 text-muted">{{ $card['note'] }}</p>
                    @else
                        <ul class="m-0 flex list-none flex-col gap-1 p-0">
                            @foreach ($card['items'] as $item)
                                <li class="flex items-center justify-between gap-3">
                                    <a href="{{ $item['url'] }}">{{ $item['label'] }}</a>
                                    <span @class(['ui-pill', 'ui-pill-warn' => $item['count'] > 0, 'ui-pill-mute' => $item['count'] === 0])>{{ $item['count'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endforeach
        </div>
    @endif
</div>
