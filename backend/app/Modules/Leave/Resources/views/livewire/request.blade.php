{{--
    One leave request (Requests\Show): $view (a LeaveRequestView) with $dates, $days, $askedAt and $decidedAt as shown;
    the balance of its type ($waits: whether it still waits, which names the figures; for a leave year that has closed,
    $closedYear names it and $closedParts lists what was had and what became of it); who else is away ($away: name,
    type, dates, status); $statusLabel, where it stands in words; Approve and Reject while $mayDecide, each behind its confirm dialog ($confirmApprove,
    $confirmReject); a note when it is the viewer's own ($own).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('leave.eyebrow')" :title="__('leave.requests.show_title', ['name' => $view->staffName])" :subtitle="$view->position">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('leave.requests.back') }}</a>
            @if ($mayDecide)
                <button type="button" class="ui-btn" wire:click="askReject">{{ __('leave.requests.reject') }}</button>
                <button type="button" class="ui-btn ui-btn-primary" wire:click="askApprove">{{ __('leave.requests.approve') }}</button>
            @endif
        </x-slot:actions>
    </x-ui::page-header>
    <x-ui::flash />
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($asking === 'approve')
        <x-ui::confirm-dialog :message="$confirmApprove" reason :reason-required="false" :reason-label="__('leave.requests.note_label')" :reason-hint="__('leave.requests.note_hint')"
            :max-reason="500" confirm="confirmApprove" cancel="stopAsking" :confirm-label="__('leave.requests.approve')" />
    @endif

    @if ($asking === 'reject')
        <x-ui::confirm-dialog :message="$confirmReject" reason :reason-label="__('leave.requests.reason_label')" :reason-hint="__('leave.requests.reason_hint')"
            :max-reason="500" danger confirm="confirmReject" cancel="stopAsking" :confirm-label="__('leave.requests.reject')" />
    @endif

    @if ($own && $waits)
        <p class="ui-note m-0">{{ __('leave.requests.own') }}</p>
    @endif

    <section class="ui-panel" aria-labelledby="request-heading">
        <h2 id="request-heading" class="mt-0 text-lg">{{ $view->leaveTypeName }}</h2>
        <dl class="grid grid-cols-1 gap-x-4 gap-y-2 md:grid-cols-2">
            <div>
                <dt class="text-muted">{{ __('leave.requests.dates') }}</dt>
                <dd class="m-0">{{ $dates }}</dd>
            </div>
            <div>
                <dt class="text-muted">{{ __('leave.requests.days') }}</dt>
                <dd class="m-0">{{ $days }}</dd>
            </div>
            <div class="md:col-span-2">
                <dt class="text-muted">{{ __('leave.requests.reason') }}</dt>
                <dd class="m-0 whitespace-pre-line">{{ $view->reason }}</dd>
            </div>
            <div>
                <dt class="text-muted">{{ __('leave.requests.asked_on') }}</dt>
                <dd class="m-0">{{ $askedAt }}</dd>
            </div>
            <div>
                <dt class="text-muted">{{ __('leave.requests.status') }}</dt>
                <dd class="m-0">{{ $statusLabel }}</dd>
            </div>
            @if ($view->decidedByName !== null)
                <div>
                    <dt class="text-muted">{{ __('leave.requests.decided_by') }}</dt>
                    <dd class="m-0">{{ __('leave.requests.decided_by_on', ['name' => $view->decidedByName, 'at' => $decidedAt]) }}</dd>
                </div>
            @endif
            @if ($view->decisionNote !== null)
                <div class="md:col-span-2">
                    <dt class="text-muted">{{ __('leave.requests.decision_note') }}</dt>
                    <dd class="m-0 whitespace-pre-line">{{ $view->decisionNote }}</dd>
                </div>
            @endif
        </dl>
    </section>

    <section class="ui-panel" aria-labelledby="balance-heading">
        <h2 id="balance-heading" class="mt-0 text-lg">{{ __('leave.requests.balance_title', ['type' => $view->leaveTypeName]) }}</h2>
        @if ($closedYear !== null)
            <p class="ui-note mt-0">{{ __('leave.requests.year_closed', ['year' => $closedYear]) }}</p>
            <dl class="grid grid-cols-2 gap-x-4 gap-y-1 md:grid-cols-4">
                @foreach ($closedParts as [$label, $part])
                    <div>
                        <dt class="text-muted">{{ $label }}</dt>
                        <dd class="m-0 tabular-nums">{{ $part }}</dd>
                    </div>
                @endforeach
            </dl>
        @else
            <dl class="grid grid-cols-2 gap-x-4 gap-y-1 md:grid-cols-4">
                <div>
                    <dt class="text-muted">{{ __('leave.requests.entitled') }}</dt>
                    <dd class="m-0 tabular-nums">{{ $view->entitled }}</dd>
                </div>
                <div>
                    <dt class="text-muted">{{ __('leave.requests.used') }}</dt>
                    <dd class="m-0 tabular-nums">{{ $view->used }}</dd>
                </div>
                <div>
                    <dt class="text-muted">{{ __($waits ? 'leave.requests.waiting_with_this' : 'leave.requests.waiting') }}</dt>
                    <dd class="m-0 tabular-nums">{{ $view->waiting }}</dd>
                </div>
                <div>
                    <dt class="text-muted">{{ __($waits ? 'leave.requests.left_if_approved' : 'leave.requests.left') }}</dt>
                    <dd class="m-0 tabular-nums">{{ $view->leftIfApproved }}</dd>
                </div>
            </dl>
        @endif
    </section>

    <section class="ui-panel flex flex-col gap-3" aria-labelledby="away-heading">
        <h2 id="away-heading" class="m-0 text-lg">{{ __('leave.requests.others_away') }}</h2>
        @if ($away === [])
            <p class="m-0 text-muted">{{ __('leave.requests.nobody_away') }}</p>
        @else
            <div class="ui-table-wrap">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('leave.requests.name') }}</th>
                            <th scope="col">{{ __('leave.requests.type') }}</th>
                            <th scope="col">{{ __('leave.requests.dates') }}</th>
                            <th scope="col">{{ __('leave.requests.status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($away as $row)
                            <tr>
                                <td>{{ $row['name'] }}</td>
                                <td>{{ $row['type'] }}</td>
                                <td>{{ $row['dates'] }}</td>
                                <td>{{ $row['status'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
