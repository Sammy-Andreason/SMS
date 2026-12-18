{{--
    The months of the books and their close (Periods): the next month to close with its checklist (each line passed,
    blocking, or a warning with a box for the reason it is closed over) and Close; each financial year's months with
    their status and who closed them, Reopen on the latest closed month (with its confirm dialog and reason); the event
    log with each close's reasons; the month-end pack panel of the closed months (its own component).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.books.eyebrow')" :title="__('ledger.periods.title')" :subtitle="__('ledger.periods.intro')" />
    <x-ui::flash />
    {{-- While the Close dialog is open its refusal shows in it only, never here as well (browser test M16). --}}
    @if ($asking !== 'close')
        @error('formError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror
    @endif

    @if ($asking === 'close')
        <x-ui::confirm-dialog :message="__('ledger.periods.close_confirm', ['month' => $closeMonth])" :warning="__('ledger.periods.close_warning')"
            confirm="confirmClose" cancel="stopAsking" :confirm-label="__('ledger.periods.close')">
            {{-- A refused close says why here, where the person is looking (live test M2). --}}
            @error('formError')
                <p id="confirm-dialog-refusal" class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror
        </x-ui::confirm-dialog>
    @endif

    @if ($asking === 'reopen')
        <x-ui::confirm-dialog :message="__('ledger.periods.reopen_confirm', ['month' => $reopenMonth])" :warning="__('ledger.periods.reopen_warning')"
            reason danger confirm="confirmReopen" cancel="stopAsking" :confirm-label="__('ledger.periods.reopen')" />
    @endif

    <section class="ui-panel flex flex-col gap-3" aria-labelledby="next-month">
        @if ($next === null)
            <h2 id="next-month" class="m-0 text-lg font-semibold">{{ __('ledger.periods.none_open') }}</h2>
        @else
            <h2 id="next-month" class="m-0 text-lg font-semibold">{{ __('ledger.periods.next', ['month' => $next]) }}</h2>
            @unless ($mayClose)
                <p class="m-0 text-muted">{{ __('ledger.periods.checks_for_closer') }}</p>
            @endunless
            <ul class="m-0 flex list-none flex-col gap-3 p-0">
                @foreach ($checks as $check)
                    <li wire:key="check-{{ $check['field'] }}" class="flex flex-col gap-1">
                        <div class="flex flex-wrap items-baseline gap-2">
                            <span @class(['ui-pill', 'ui-pill-good' => $check['passed'], 'ui-pill-bad' => ! $check['passed'] && $check['blocks'], 'ui-pill-warn' => ! $check['passed'] && ! $check['blocks']])>
                                {{ $check['passed'] ? __('ledger.periods.passed') : ($check['blocks'] ? __('ledger.periods.blocks') : __('ledger.periods.warning')) }}
                            </span>
                            <span>{{ $check['label'] }}</span>
                        </div>
                        @if ($check['message'] !== null)
                            <p @class(['ui-note m-0', 'ui-note-bad' => $check['blocks'], 'ui-note-warn' => ! $check['blocks']])>{{ $check['message'] }}</p>
                        @endif
                        @if (! $check['passed'] && ! $check['blocks'] && $mayClose)
                            <div class="max-w-xl">
                                <x-ui::field.text :name="'reasons.'.$check['field']" :label="__('ledger.periods.reason')" :hint="$check['hint']" maxlength="1000" full />
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($notEnded !== null)
                <p class="ui-note m-0">{{ __('ledger.periods.not_ended', ['day' => $notEnded]) }}</p>
            @elseif ($blocked)
                <p class="ui-note m-0">{{ __('ledger.periods.put_right_first') }}</p>
            @elseif ($mayClose)
                <div>
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="askClose('{{ $nextId }}')">{{ __('ledger.periods.close') }}</button>
                </div>
            @endif
        @endif
    </section>

    @if ($mayPack)
        <livewire:ledger::month-end-pack-panel />
    @endif

    @foreach ($years as $year)
        <div class="ui-table-wrap" wire:key="year-{{ $year['name'] }}">
            <table class="ui-table">
                <caption class="text-left font-semibold">{{ __('ledger.periods.year', ['year' => $year['name']]) }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('ledger.periods.month') }}</th>
                        <th scope="col">{{ __('ledger.periods.status') }}</th>
                        <th scope="col">{{ __('ledger.periods.closed_by_heading') }}</th>
                        <th scope="col"><span class="sr-only">{{ __('ledger.periods.actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($year['months'] as $month)
                        <tr wire:key="month-{{ $month['id'] }}">
                            <td>{{ $month['month'] }}</td>
                            <td><span @class(['ui-pill', 'ui-pill-mute' => $month['closed'] || $month['beforeBooks'], 'ui-pill-info' => ! $month['closed'] && ! $month['beforeBooks']])>{{ $month['closed'] ? __('ledger.periods.status_closed') : ($month['beforeBooks'] ? __('ledger.periods.status_before_books') : __('ledger.periods.status_open')) }}</span></td>
                            <td>{{ $month['closedBy'] }}</td>
                            <td class="text-right">
                                @if ($reopenable === $month['id'])
                                    <button type="button" class="ui-btn ui-btn-danger" wire:click="askReopen('{{ $month['id'] }}')">{{ __('ledger.periods.reopen') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    <section class="flex flex-col gap-2" aria-labelledby="period-events">
        <h2 id="period-events" class="m-0 text-lg font-semibold">{{ __('ledger.periods.events') }}</h2>
        @if ($events === [])
            <p class="m-0 text-muted">{{ __('ledger.periods.no_events') }}</p>
        @else
            <div class="ui-table-wrap">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('ledger.periods.when') }}</th>
                            <th scope="col">{{ __('ledger.periods.month') }}</th>
                            <th scope="col">{{ __('ledger.periods.what') }}</th>
                            <th scope="col">{{ __('ledger.periods.who') }}</th>
                            <th scope="col">{{ __('ledger.periods.why') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($events as $event)
                            <tr wire:key="event-{{ $event['id'] }}">
                                <td>{{ $event['when'] }}</td>
                                <td>{{ $event['month'] }}</td>
                                <td>{{ $event['action'] }}</td>
                                <td>{{ $event['who'] }}</td>
                                <td>
                                    {{ $event['reason'] }}
                                    @foreach ($event['overrides'] as $override)
                                        <span class="block">{{ $override }}</span>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
