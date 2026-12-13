{{--
    The attendance held for review (Review): the undecided held changes, oldest first ($rows: student, section, day,
    change, who recorded it, when it was recorded and received), each with Accept and Decline behind a confirm dialog
    naming the student ($askedStudent); $total is how many wait in all.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('attendance.eyebrow')" :title="__('attendance.review.title')" :subtitle="__('attendance.review.subtitle')" />
    <x-ui::flash />
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($asking === 'accept')
        <x-ui::confirm-dialog :message="__('attendance.review.accept_confirm', ['student' => $askedStudent])" :warning="__('attendance.review.accept_warning')"
            confirm="confirmAccept" cancel="stopAsking" :confirm-label="__('attendance.review.accept')" />
    @endif

    @if ($asking === 'decline')
        <x-ui::confirm-dialog :message="__('attendance.review.decline_confirm', ['student' => $askedStudent])" :warning="__('attendance.review.decline_warning')"
            danger confirm="confirmDecline" cancel="stopAsking" :confirm-label="__('attendance.review.decline')" />
    @endif

    @if ($rows === [])
        <x-ui::empty-state :title="__('attendance.review.none')" />
    @else
        @if ($total > count($rows))
            <p class="ui-note m-0">{{ __('attendance.review.showing', ['shown' => count($rows), 'total' => $total]) }}</p>
        @endif
        <div class="ui-table-wrap">
            <table class="ui-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('attendance.review.student') }}</th>
                        <th scope="col">{{ __('attendance.review.section') }}</th>
                        <th scope="col">{{ __('attendance.review.day') }}</th>
                        <th scope="col">{{ __('attendance.review.change_heading') }}</th>
                        <th scope="col">{{ __('attendance.review.recorded_by') }}</th>
                        <th scope="col">{{ __('attendance.review.recorded_at') }}</th>
                        <th scope="col">{{ __('attendance.review.received_at') }}</th>
                        <th scope="col"><span class="sr-only">{{ __('attendance.review.actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="held-{{ $row['id'] }}">
                            <td>{{ $row['student'] }}</td>
                            <td>{{ $row['section'] }}</td>
                            <td>{{ $row['day'] }}</td>
                            <td>{{ $row['change'] }}</td>
                            <td>{{ $row['recordedBy'] }}</td>
                            <td>{{ $row['recordedAt'] }}</td>
                            <td>{{ $row['receivedAt'] }}</td>
                            <td class="text-right whitespace-nowrap">
                                <button type="button" class="ui-btn ui-btn-primary" wire:click="askAccept('{{ $row['id'] }}')">{{ __('attendance.review.accept') }}</button>
                                <button type="button" class="ui-btn" wire:click="askDecline('{{ $row['id'] }}')">{{ __('attendance.review.decline') }}</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
