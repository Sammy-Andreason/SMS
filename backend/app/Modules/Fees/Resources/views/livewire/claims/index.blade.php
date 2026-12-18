{{--
    The payment proof queue (Claims\Index): a tab each for waiting, confirmed and not matched ($rows, at most SHOWN of
    $total). A waiting row's Check opens the panel ($opened): the account to confirm into, the duplicate finding for it,
    Confirm (only with $mayConfirm) and Reject with a reason. The receiving accounts are set below by $maySetup.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.nav.fees')" :title="__('fees.claims.title')" :subtitle="__('fees.claims.subtitle')" />
    <x-ui::flash />
    @if ($printUrl !== null)
        <p class="m-0"><a href="{{ $printUrl }}" target="_blank" rel="noopener" class="ui-btn ui-btn-sm">{{ __('fees.claims.print_receipt') }}</a></p>
    @endif

    {{-- A refusal with no field of its own: in the panel while one is open, else here, so it is never invisible. --}}
    @if ($opened === null)
        @error('formError')
            <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
        @enderror
    @endif

    <x-ui::tabs :tabs="$tabs" :labels="$tabLabels" :current="$tab" :label="__('fees.claims.tabs_label')" />

    @if ($opened !== null)
        <section class="flex flex-col gap-4 rounded-ui border border-line bg-surface p-4" aria-labelledby="claim-panel-title" wire:key="claim-panel-{{ $openId }}">
            <h2 id="claim-panel-title" class="m-0 text-lg">{{ __('fees.claims.panel_title', ['name' => $opened['child']]) }}</h2>

            {{-- What is checked against the statement (browser test M17): one label and value a row, so it reads on a phone. --}}
            <dl class="m-0 grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5">
                <dt class="text-muted">{{ __('fees.claims.col.amount') }}</dt>
                <dd class="m-0 font-semibold">{{ $opened['amount'] }} <span class="font-normal text-muted">{{ $opened['method'] }}</span></dd>
                <dt class="text-muted">{{ __('fees.claims.col.journal') }}</dt>
                <dd class="m-0 break-words">{{ $opened['journal'] }}</dd>
                <dt class="text-muted">{{ __('fees.claims.col.paid_on') }}</dt>
                <dd class="m-0">{{ $opened['paidOn'] }}</dd>
                <dt class="text-muted">{{ __('fees.claims.col.sent_by') }}</dt>
                <dd class="m-0">{{ $opened['sentBy'] }} <span class="block text-muted">{{ $opened['sentAt'] }}</span></dd>
                @if ($opened['note'] !== null)
                    <dt class="text-muted">{{ __('fees.claims.col.note') }}</dt>
                    <dd class="m-0 break-words">{{ $opened['note'] }}</dd>
                @endif
                <dt class="text-muted">{{ __('fees.claims.col.screenshot') }}</dt>
                <dd class="m-0"><button type="button" class="text-accent hover:underline" wire:click="openScreenshot('{{ $opened['id'] }}')">{{ __('fees.claims.view_screenshot') }}</button></dd>
            </dl>

            <x-ui::field.select name="account" :label="__('fees.claims.account')" :options="$opened['accountOptions']" live required />

            @if ($opened['refusal'] !== null || $opened['elsewhere'] !== null)
                <div class="ui-note ui-note-bad m-0" role="alert">
                    <p class="m-0 font-semibold">{{ __('fees.claims.duplicate_refused') }}</p>
                    @if ($opened['refusal'] !== null)
                        <p class="m-0">{{ $opened['refusal'] }}</p>
                    @endif
                    @if ($opened['elsewhere'] !== null)
                        <p class="m-0">{{ $opened['elsewhere'] }}</p>
                    @endif
                </div>
            @endif
            @if ($opened['warnings'] !== [])
                <ul class="ui-note ui-note-warn m-0 list-none">
                    @foreach ($opened['warnings'] as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            @endif

            <x-ui::field.post-on-today :offer="$offerPostOnToday" :label="__('fees.payments.record.post_on_today')" :hint="__('fees.payments.record.post_on_today_hint')" />
            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror

            <div class="flex flex-wrap justify-end gap-2">
                <button type="button" class="ui-btn" wire:click="close">{{ __('fees.claims.close') }}</button>
                <button type="button" class="ui-btn" wire:click="askReject" wire:loading.attr="disabled">{{ __('fees.claims.reject') }}</button>
                {{-- No Confirm over a number the confirm would refuse (pilot browser test, Major 2): the panel says what to do. --}}
                @if ($mayConfirm && $opened['refusal'] === null && $opened['elsewhere'] === null)
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="askConfirm" wire:loading.attr="disabled">{{ __('fees.claims.confirm') }}</button>
                @endif
            </div>
        </section>

        {{-- Confirm and Reject ask first (browser test M18): Confirm posts a receipt; Reject's reason is read by the parent. --}}
        @if ($asking === 'confirm' && $opened['question'] !== null)
            <x-ui::confirm-dialog :message="$opened['question']" :warning="__('fees.claims.confirm_warning')"
                confirm="confirm" cancel="stopAsking" :confirm-label="__('fees.claims.confirm')" />
        @elseif ($asking === 'reject' && $opened['question'] !== null)
            <x-ui::confirm-dialog :message="$opened['question']" :warning="__('fees.claims.reject_warning')" reason danger
                :reason-label="__('fees.claims.reason_label')" :reason-hint="__('fees.claims.reason_hint')" :max-reason="\App\Modules\Fees\Actions\RejectPaymentClaim::MAX_REASON"
                confirm="reject" cancel="stopAsking" :confirm-label="__('fees.claims.reject')" />
        @endif
    @endif

    @if ($rows === [])
        <x-ui::empty-state :title="$emptyTitle" />
    @else
        @if ($total > count($rows))
            <p class="ui-note m-0">{{ __('fees.claims.showing', ['shown' => count($rows), 'total' => $total]) }}</p>
        @endif
        <div class="ui-table-wrap">
            <table class="ui-table ui-table-pin-end">
                <thead>
                    <tr>
                        <th scope="col">{{ __('fees.claims.col.child') }}</th>
                        <th scope="col">{{ __('fees.claims.col.owes') }}</th>
                        <th scope="col">{{ __('fees.claims.col.amount') }}</th>
                        <th scope="col">{{ __('fees.claims.col.journal') }}</th>
                        <th scope="col">{{ __('fees.claims.col.paid_on') }}</th>
                        <th scope="col">{{ __('fees.claims.col.sent_by') }}</th>
                        <th scope="col">{{ __('fees.claims.col.note') }}</th>
                        <th scope="col">{{ __('fees.claims.col.screenshot') }}</th>
                        @if ($tab === 'confirmed')
                            <th scope="col">{{ __('fees.claims.col.receipt') }}</th>
                        @elseif ($tab === 'rejected')
                            <th scope="col">{{ __('fees.claims.col.reason') }}</th>
                        @else
                            <th scope="col" class="ui-pin-end"><span class="sr-only">{{ __('fees.claims.col.actions') }}</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="claim-{{ $row['id'] }}" @if ($row['id'] === $openId) aria-current="true" @endif>
                            <td>
                                <span class="font-semibold">{{ $row['child'] }}</span>
                                <span class="block text-muted">{{ $row['section'] }} · {{ $row['admissionNo'] }}</span>
                            </td>
                            <td>{{ $row['owes'] }}</td>
                            <td>{{ $row['amount'] }} <span class="block text-muted">{{ $row['method'] }}</span></td>
                            <td>{{ $row['journal'] }}</td>
                            <td>{{ $row['paidOn'] }}</td>
                            <td>{{ $row['sentBy'] }} <span class="block text-muted">{{ $row['sentAt'] }}</span></td>
                            <td>{{ $row['note'] }}</td>
                            <td><button type="button" class="text-accent hover:underline" wire:click="openScreenshot('{{ $row['id'] }}')">{{ __('fees.claims.view_screenshot') }}</button></td>
                            @if ($tab === 'confirmed')
                                <td>
                                    @if ($row['receipt'] !== null)
                                        <a href="{{ $row['receipt']['url'] }}" class="font-semibold text-accent hover:underline">{{ $row['receipt']['no'] }}</a>
                                    @endif
                                    <span class="block text-muted">{{ $row['checkedAt'] }}</span>
                                </td>
                            @elseif ($tab === 'rejected')
                                <td>
                                    @if ($row['recorded'] !== null)
                                        <span class="ui-pill ui-pill-good">{{ __('fees.claims.already_recorded') }}</span>
                                        <a href="{{ $row['recorded']['url'] }}" class="font-semibold text-accent hover:underline">{{ $row['recorded']['no'] }}</a>
                                        <span class="block">{{ $row['reason'] }}</span>
                                    @else
                                        {{ $row['reason'] }}
                                    @endif
                                    <span class="block text-muted">{{ $row['checkedAt'] }}</span>
                                </td>
                            @else
                                {{-- Kept in view at the right edge, so a phone need not scroll the table to reach Check (browser tests M17, N2: the header is pinned with it). --}}
                                <td class="ui-pin-end bg-surface text-right whitespace-nowrap">
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="open('{{ $row['id'] }}')">{{ __('fees.claims.open') }}</button>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($maySetup)
        <section class="flex flex-col gap-3" aria-labelledby="claim-accounts-title">
            <h2 id="claim-accounts-title" class="m-0 text-lg">{{ __('fees.claims.accounts.title') }}</h2>
            <p class="m-0 text-muted">{{ __('fees.claims.accounts.hint') }}</p>
            {{-- Not the kit form: its formError would repeat the panel's refusal here (the panel shows it). --}}
            <form wire:submit="saveAccounts" class="flex flex-col gap-3" novalidate>
                <div class="grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-3.5 md:grid-cols-2">
                    <x-ui::field.select name="mbobAccount" :label="__('fees.claims.accounts.mbob')" :options="$mbobOptions" :placeholder="__('fees.claims.accounts.none')" />
                    <x-ui::field.select name="mpayAccount" :label="__('fees.claims.accounts.mpay')" :options="$mpayOptions" :placeholder="__('fees.claims.accounts.none')" />
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="ui-btn ui-btn-primary" wire:loading.attr="disabled" wire:target="saveAccounts">{{ __('fees.claims.accounts.save') }}</button>
                </div>
            </form>
        </section>
    @endif
</div>
