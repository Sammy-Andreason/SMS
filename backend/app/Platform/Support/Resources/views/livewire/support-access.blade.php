{{--
    Support access: grant (a duration and a button), then the grants, newest first, each with its status and the
    requests made under it. $grants (SupportGrant list), $activity (grant id => its changes and its requests, AuditEvent lists), $durations, and
    the school's $timezone (times are shown in it).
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
            <article class="flex flex-col gap-2 border-t border-line pt-3 first:border-t-0 first:pt-0" wire:key="grant-{{ $grant->id }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($grant->isActive())
                            <span class="ui-pill ui-pill-good">{{ __('support.access.active') }}</span>
                        @elseif ($grant->revoked_at !== null && $grant->revoked_at->lessThan($grant->expires_at))
                            <span class="ui-pill ui-pill-mute">{{ __('support.access.revoked_status') }}</span>
                        @else
                            <span class="ui-pill ui-pill-mute">{{ __('support.access.expired') }}</span>
                        @endif
                        <span class="text-muted">
                            {{ __('support.access.window', ['from' => $grant->created_at->copy()->setTimezone($timezone)->format('j M Y H:i'), 'to' => $grant->endsAt()->copy()->setTimezone($timezone)->format('j M Y H:i')]) }}
                        </span>
                    </div>
                    @if ($grant->isActive())
                        <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askRevoke('{{ $grant->id }}')">{{ __('support.access.revoke') }}</button>
                    @endif
                </div>

                @php($done = $activity[$grant->id])
                @if ($done['changes'] === [] && $done['requests'] === [])
                    <p class="m-0 text-muted">{{ __('support.access.no_requests') }}</p>
                @endif
                @foreach (['changes' => 'support.access.changes', 'requests' => 'support.access.requests'] as $kind => $heading)
                    @if ($done[$kind] !== [])
                        <h3 class="m-0 text-[13px] font-semibold">{{ __($heading) }}</h3>
                        <ul class="m-0 flex list-none flex-col gap-1 p-0 text-[13px]">
                            @foreach ($done[$kind] as $event)
                                <li class="flex flex-wrap gap-2" wire:key="event-{{ $event->id }}">
                                    <span class="text-muted">{{ $event->occurred_at->copy()->setTimezone($timezone)->format('j M Y H:i:s') }}</span>
                                    @if ($kind === 'changes')
                                        <span>{{ $event->action }}</span>
                                    @elseif (is_string($event->after['page'] ?? null) || is_string($event->after['path'] ?? null))
                                        <code>{{ $event->after['page'] ?? $event->after['path'] }}</code>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endforeach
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
