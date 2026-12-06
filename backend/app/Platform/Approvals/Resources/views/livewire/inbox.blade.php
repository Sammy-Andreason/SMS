{{-- The approvals inbox (Livewire\Inbox): each queue the viewer may decide, how many wait, and the module's own page. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('approvals.eyebrow')" :title="__('approvals.title')" :subtitle="__('approvals.intro')" />
    <section class="ui-panel flex flex-col gap-2" aria-label="{{ __('approvals.title') }}">
        <ul class="m-0 flex list-none flex-col gap-1 p-0">
            @foreach ($queues as $queue)
                <li class="flex items-center justify-between gap-3" wire:key="queue-{{ $loop->index }}">
                    <a href="{{ $queue['url'] }}">{{ $queue['label'] }}</a>
                    <span @class(['ui-pill', 'ui-pill-warn' => $queue['count'] > 0, 'ui-pill-mute' => $queue['count'] === 0])>{{ $queue['count'] }}</span>
                </li>
            @endforeach
        </ul>
    </section>
</div>
