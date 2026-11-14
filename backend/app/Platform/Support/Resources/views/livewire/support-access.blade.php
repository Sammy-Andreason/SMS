{{--
    Support access: grant (a duration and a button), then the grants, newest first ($grants, rows built by the
    component: status, window, counts, and the changes and pages opened of the latest grant and the one expanded).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('support.access.eyebrow')" :title="__('support.access.title')" :subtitle="__('support.access.subtitle')" />

    <x-ui::flash />

    <div class="ui-panel">
        <x-ui::form submit="grant" :submit-label="__('support.access.grant')">
            <x-ui::field.select name="hours" :label="__('support.access.duration')" :options="$durations" :placeholder="false" required />
        </x-ui::form>
    </div>

    <section class="ui-panel flex flex-col gap-4" aria-labelledby="support-grants">
        <h2 id="support-grants" class="m-0 text-[17px]">{{ __('support.access.grants') }}</h2>

        @forelse ($grants as $grant)
            <article class="flex flex-col gap-2 border-t border-line pt-3 first:border-t-0 first:pt-0" wire:key="grant-{{ $grant['id'] }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <span @class(['ui-pill', 'ui-pill-'.$grant['tone']])>{{ $grant['status'] }}</span>
                        <span class="text-muted">{{ $grant['window'] }}</span>
                    </div>
                    @if ($grant['active'])
                        <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askRevoke('{{ $grant['id'] }}')">{{ __('support.access.revoke') }}</button>
                    @endif
                </div>

                @if ($grant['counts']['changes'] === 0 && $grant['counts']['requests'] === 0)
                    <p class="m-0 text-muted">{{ __('support.access.no_requests') }}</p>
                @elseif (! $grant['open'])
                    <button type="button" class="ui-btn ui-btn-ghost ui-btn-sm self-start" wire:click="expand('{{ $grant['id'] }}')">
                        {{ __('support.access.show_activity', $grant['counts']) }}
                    </button>
                @else
                    @foreach (['changes' => 'support.access.changes', 'requests' => 'support.access.requests'] as $kind => $heading)
                        @if ($grant[$kind] !== [])
                            <h3 class="m-0 text-[13px] font-semibold">{{ __($heading) }}</h3>
                            <ul class="m-0 flex list-none flex-col gap-1 p-0 text-[13px]">
                                @foreach ($grant[$kind] as $line)
                                    <li class="flex flex-wrap gap-2" wire:key="event-{{ $line['id'] }}">
                                        <span class="text-muted">{{ $line['at'] }}</span>
                                        @if ($kind === 'changes')
                                            <span>{{ $line['text'] }}</span>
                                        @else
                                            <code>{{ $line['text'] }}</code>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endforeach
                @endif
            </article>
        @empty
            <x-ui::empty-state :title="__('support.access.none_title')" :body="__('support.access.none_body')" />
        @endforelse
    </section>

    @if ($revokingId !== null)
        <x-ui::confirm-dialog :message="__('support.access.revoke_confirm')" confirm="revoke" cancel="cancelRevoke"
            :confirm-label="__('support.access.revoke')" danger />
    @endif
</div>
