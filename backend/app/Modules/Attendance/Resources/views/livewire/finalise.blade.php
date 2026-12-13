{{--
    Finalising a month's attendance (Finalise): the current year's months ($months: key, label, state finalised, open
    or not_over, who finalised it, how many held changes wait), Finalise on an open month behind a confirm dialog
    naming the month ($askedMonth).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('attendance.eyebrow')" :title="__('attendance.finalise.title')" :subtitle="__('attendance.finalise.subtitle')" />
    <x-ui::flash />
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($asking === 'finalise')
        <x-ui::confirm-dialog :message="__('attendance.finalise.confirm', ['month' => $askedMonth])" :warning="__('attendance.finalise.warning')"
            confirm="confirmFinalise" cancel="stopAsking" :confirm-label="__('attendance.finalise.finalise')" />
    @endif

    @if ($months === [])
        <x-ui::empty-state :title="__('attendance.finalise.no_year')" />
    @else
        <div class="ui-table-wrap">
            <table class="ui-table">
                <caption class="text-left font-semibold">{{ __('attendance.finalise.year', ['year' => $year]) }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('attendance.finalise.month') }}</th>
                        <th scope="col">{{ __('attendance.finalise.state') }}</th>
                        <th scope="col"><span class="sr-only">{{ __('attendance.finalise.actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($months as $month)
                        <tr wire:key="month-{{ $month['key'] }}">
                            <td>{{ $month['label'] }}</td>
                            <td>
                                @if ($month['state'] === 'finalised')
                                    <span class="ui-pill ui-pill-mute">{{ __('attendance.finalise.state_finalised') }}</span>
                                    <span class="block text-muted">{{ $month['by'] }}</span>
                                @elseif ($month['state'] === 'open')
                                    <span class="ui-pill ui-pill-info">{{ __('attendance.finalise.state_open') }}</span>
                                @else
                                    <span class="ui-pill">{{ __('attendance.finalise.not_over_yet') }}</span>
                                @endif
                            </td>
                            <td class="text-right">
                                <div class="flex flex-wrap items-center justify-end gap-3">
                                    @if ($month['waiting'] > 0)
                                        <span class="ui-note ui-note-warn m-0">{{ trans_choice('attendance.finalise.held_waiting', $month['waiting'], ['count' => $month['waiting']]) }}</span>
                                    @endif
                                    @if ($month['state'] === 'open')
                                        <button type="button" class="ui-btn ui-btn-primary" wire:click="askFinalise('{{ $month['key'] }}')">{{ __('attendance.finalise.finalise') }}</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
