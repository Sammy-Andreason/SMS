{{--
    One student's fees: per enrolment, newest year first, the billing period and what was agreed, the plan history
    and the student's own heads (the defaults while no fee enrolment exists), and its charges with what is still owed;
    then the student's payments, with what went to charges and what is held in advance (a voided one struck through,
    holding nothing). With fees.charge.adjust, Add charge opens the ad hoc charge form, which says so when the head
    chosen is charged once; and each charge offers Cancel (fees.charge.adjust) and Write off (fees.writeoff.request)
    in the kit's confirm dialog, or says what waits for the principal on it. Each payment shows what refunds hold of it,
    and one holding advance offers Request refund (fees.refund.request) in the same dialog. At the top (C12): what is
    owed, what of it is overdue, and what is held in advance (with what refunds asked for hold of it); each charge's
    status word; Record payment and Propose concession by permission; the statement as a PDF for all who see the page;
    and, with fees.charge.adjust, "advance could be applied" with Apply when free advance meets a charge owed. While a
    plan discount can still be earned (pilot plan F2.4): what to pay by when under the balance, and beside each charge
    with a live offer what it would be less (ruling C-10).
    The security deposit ($deposit, pilot plan B2.6), while shown: what is held beside the balance; Record deposit and
    Release deposit (fees.deposit.record) with their forms; the history of deposits (print, Void where allowed) and
    releases; and the void dialog.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.student.eyebrow')" :title="$name" :subtitle="__('people.students.admission_no_is', ['no' => $student->admission_no])">
        <x-slot:actions>
                @if ($studentUrl !== null)
                    <a href="{{ $studentUrl }}" class="ui-btn">{{ __('fees.student.back') }}</a>
                @endif
                @if ($proposeUrl !== null)
                    <a href="{{ $proposeUrl }}" class="ui-btn">{{ __('fees.student.propose_concession') }}</a>
                @endif
                @if ($recordUrl !== null)
                    <a href="{{ $recordUrl }}" class="ui-btn ui-btn-primary">{{ __('fees.student.record_payment') }}</a>
                @endif
                @if ($deposit['canRecord'])
                    <button type="button" class="ui-btn" wire:click="openDeposit">{{ __('fees.student.deposits.record') }}</button>
                @endif
                @if ($deposit['canRelease'])
                    <button type="button" class="ui-btn" wire:click="openRelease">{{ __('fees.student.deposits.release') }}</button>
                @endif
                @if ($canAdjust && ! $adding && $enrolments !== [])
                    <button type="button" class="ui-btn" wire:click="addCharge">{{ __('fees.adhoc.add') }}</button>
                @endif
        </x-slot:actions>
    </x-ui::page-header>

    @if (session('status'))
        <p class="ui-note ui-note-good m-0" role="status">{{ session('status') }}</p>
    @endif

    <section class="ui-panel" aria-labelledby="student-fees-balance">
        <h2 id="student-fees-balance" class="sr-only">{{ __('fees.student.balance.title') }}</h2>
        <dl @class(['m-0 grid gap-x-6 gap-y-1.5', 'sm:grid-cols-3' => ! $deposit['shown'], 'sm:grid-cols-4' => $deposit['shown']])>
            <div><dt class="text-muted">{{ __('fees.student.balance.owed') }}</dt><dd class="m-0 text-[20px] font-semibold tabular-nums">{{ $balance['owed'] }}</dd></div>
            <div><dt class="text-muted">{{ __('fees.student.balance.overdue') }}</dt><dd class="m-0 text-[20px] font-semibold tabular-nums">{{ $balance['overdue'] }}</dd></div>
            <div>
                <dt class="text-muted">{{ __('fees.student.balance.advance') }}</dt>
                <dd class="m-0 text-[20px] font-semibold tabular-nums">{{ $balance['advance'] }}</dd>
                @if ($balance['free'] !== null)
                    <dd class="m-0 text-muted">{{ __('fees.student.balance.free', ['amount' => $balance['free']]) }}</dd>
                @endif
            </div>
            @if ($deposit['shown'])
                {{-- Outside the balance: the deposit is never fees owed or advance (R8, R26). --}}
                <div><dt class="text-muted">{{ __('fees.student.balance.deposit') }}</dt><dd class="m-0 text-[20px] font-semibold tabular-nums">{{ $deposit['held'] }}</dd></div>
            @endif
        </dl>
        @foreach ($hints as $hint)
            {{-- What to pay by when for a plan discount, while it can still be earned (pilot plan F2.4). --}}
            <p class="ui-note m-0 mt-3" role="status">{{ $hint }}</p>
        @endforeach
        @if ($canApplyAdvance)
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <p class="ui-note ui-note-warn m-0" role="status">{{ __('fees.student.advance_could_apply', ['amount' => $freeAdvance]) }}</p>
                <button type="button" class="ui-btn" wire:click="applyAdvance">{{ __('fees.attention.apply') }}</button>
            </div>
        @endif
        @error('formError')
            <p class="ui-note ui-note-bad m-0 mt-2" role="alert">{{ $message }}</p>
        @enderror
        <form class="mt-3 flex flex-wrap items-end gap-2" wire:submit="statement" aria-label="{{ __('fees.student.statement') }}">
            <label class="ui-label">
                {{ __('fees.student.statement_from') }}
                <input type="date" class="ui-input" wire:model="statementFrom" @error('statementFrom') aria-invalid="true" @enderror>
            </label>
            <label class="ui-label">
                {{ __('fees.student.statement_to') }}
                <input type="date" class="ui-input" wire:model="statementTo" @error('statementTo') aria-invalid="true" @enderror>
            </label>
            <button type="submit" class="ui-btn">{{ __('fees.student.statement') }}</button>
            @error('statementFrom')
                <p class="ui-error m-0" role="alert">{{ $message }}</p>
            @enderror
            @error('statementTo')
                <p class="ui-error m-0" role="alert">{{ $message }}</p>
            @enderror
        </form>
    </section>

    @if ($adding)
        <section class="ui-panel flex flex-col gap-3" aria-labelledby="student-fees-add-charge">
            <h2 id="student-fees-add-charge" class="m-0 text-[18px]">{{ __('fees.adhoc.title') }}</h2>
            <x-ui::form submit="saveCharge" :submit-label="__('fees.adhoc.save')">
                <x-ui::field.select name="chargeEnrolment" :label="__('fees.adhoc.enrolment')" :options="$enrolmentOptions" :placeholder="false" required />
                <x-ui::field.select name="chargeHead" :label="__('fees.adhoc.head')" :options="$headOptions" live required />
                @if ($onceHead)
                    <p class="ui-note ui-note-warn m-0 md:col-span-2" role="status">{{ __('fees.adhoc.once_head_note') }}</p>
                @endif
                <x-ui::field.money name="chargeAmount" :label="__('fees.adhoc.amount')" required />
                <x-ui::field.date name="chargeDueOn" :label="__('fees.adhoc.due_on')" required />
                <x-ui::field.input name="chargeDescription" :label="__('fees.adhoc.description')" :hint="__('fees.adhoc.description_hint')" :full="true" required />
                <x-ui::field.input type="month" name="chargeFrom" :label="__('fees.adhoc.covers_from')" :hint="__('fees.adhoc.covers_hint')" />
                <x-ui::field.input type="month" name="chargeTo" :label="__('fees.adhoc.covers_to')" />
            </x-ui::form>
            <div class="flex justify-end">
                <button type="button" class="ui-btn" wire:click="cancelCharge">{{ __('fees.adhoc.cancel') }}</button>
            </div>
        </section>
    @endif

    @if ($depositing)
        <section class="ui-panel flex flex-col gap-3" aria-labelledby="student-fees-record-deposit">
            <h2 id="student-fees-record-deposit" class="m-0 text-[18px]">{{ __('fees.student.deposit_form.title') }}</h2>
            <x-ui::form submit="saveDeposit" :submit-label="__('fees.student.deposit_form.save')">
                <x-ui::field.money name="depositAmount" :label="__('fees.student.deposit_form.amount')" required />
                <x-ui::field.date name="depositOn" :label="__('fees.student.deposit_form.received_on')" modifier=".live.blur" required />
                <x-ui::field.select name="depositMethod" :label="__('fees.student.deposit_form.method')" :options="$deposit['methodOptions']" :placeholder="false" live required />
                <x-ui::field.select name="depositAccount" :label="__('fees.student.deposit_form.account')" :options="$deposit['accountOptions']" :placeholder="false" required />
                @if ($deposit['needsReference'])
                    <x-ui::field.input name="depositRef" :label="$deposit['isCheque'] ? __('fees.student.deposit_form.reference_cheque') : __('fees.student.deposit_form.reference')" modifier=".live.blur" required />
                    @if ($deposit['claimWaiting'])
                        <p class="ui-note ui-note-warn m-0" role="status">{{ __('fees.student.deposit_form.claim_waiting') }}</p>
                    @endif
                @endif
                @if ($offerSameTransfer)
                    <x-ui::field.toggle name="depositSameTransfer" :label="__('fees.student.deposit_form.same_transfer')" :hint="__('fees.student.deposit_form.same_transfer_hint')" />
                @endif
                <x-ui::field.post-on-today :offer="$offerPostOnToday" :label="__('fees.student.deposit_form.post_on_today')" :hint="__('fees.student.deposit_form.post_on_today_hint')" />
                <x-ui::field.input name="depositPayer" :label="__('fees.student.deposit_form.payer')" />
                <x-ui::field.input name="depositNote" :label="__('fees.student.deposit_form.note')" />
            </x-ui::form>
            <div class="flex justify-end">
                <button type="button" class="ui-btn" wire:click="closeDepositForms">{{ __('fees.student.deposit_form.cancel') }}</button>
            </div>
        </section>
    @endif

    @if ($releasing)
        <section class="ui-panel flex flex-col gap-3" aria-labelledby="student-fees-release-deposit">
            <h2 id="student-fees-release-deposit" class="m-0 text-[18px]">{{ __('fees.student.release.title') }}</h2>
            <p class="m-0 text-muted">{{ __('fees.student.release.held', ['amount' => $deposit['available']]) }} · {{ __('fees.student.release.owed', ['amount' => $deposit['owedNow']]) }}@if ($deposit['owedNowHint'] !== null) · {{ $deposit['owedNowHint'] }}@endif{{ $deposit['stillToBill'] === null ? '' : ' · '.$deposit['stillToBill'] }}</p>
            <x-ui::form submit="saveRelease" :submit-label="__('fees.student.release.save')">
                <x-ui::field.money name="releaseRefund" :label="__('fees.student.release.refund')" />
                <x-ui::field.money name="releaseDamages" :label="__('fees.student.release.damages')" />
                <x-ui::field.money name="releaseFees" :label="__('fees.student.release.fees')" :hint="__('fees.student.release.fees_hint')" />
                <x-ui::field.input name="releaseReason" :label="__('fees.student.release.reason')" :full="true" required />
            </x-ui::form>
            <div class="flex justify-end">
                <button type="button" class="ui-btn" wire:click="closeDepositForms">{{ __('fees.student.deposit_form.cancel') }}</button>
            </div>
        </section>
    @endif

    @if ($enrolments === [])
        <x-ui::empty-state :title="__('fees.student.no_enrolments')" />
    @endif

    @foreach ($enrolments as $enrolment)
        <section class="ui-panel flex flex-col gap-3" aria-labelledby="student-fees-{{ $enrolment['id'] }}" wire:key="student-fees-{{ $enrolment['id'] }}">
            <div class="flex flex-wrap items-center gap-2">
                <h2 id="student-fees-{{ $enrolment['id'] }}" class="m-0 text-[18px]">{{ __('fees.student.enrolment', ['year' => $enrolment['year'], 'class' => $enrolment['class']]) }}</h2>
                <span class="ui-pill ui-pill-mute">{{ $enrolment['status'] }}</span>
                @if ($enrolment['onDefaults'])
                    <span class="ui-pill ui-pill-mute">{{ __('fees.setup.on_defaults') }}</span>
                @endif
            </div>

            @if (! $enrolment['setUp'])
                <p class="m-0 text-muted">{{ __('fees.student.not_set_up') }}</p>
            @endif

            @if ($enrolment['period'] !== '')
                <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
                    <dt class="text-muted">{{ __('fees.setup.period') }}</dt>
                    <dd class="m-0">{{ $enrolment['period'] }} · {{ $enrolment['kind'] }}</dd>
                </dl>

                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <caption class="text-left text-[15px] font-semibold">{{ __('fees.student.plans') }}</caption>
                        <thead><tr><th scope="col">{{ __('fees.student.plan_from') }}</th><th scope="col">{{ __('fees.setup.plan') }}</th></tr></thead>
                        <tbody>
                            @foreach ($enrolment['plans'] as $plan)
                                <tr><td>{{ $plan['from'] }}</td><td>{{ $plan['plan'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($enrolment['heads'] !== [])
                    <div class="overflow-x-auto">
                        <table class="ui-table">
                            <caption class="text-left text-[15px] font-semibold">{{ __('fees.setup.heads') }}</caption>
                            <thead><tr><th scope="col">{{ __('fees.setup.head') }}</th><th scope="col">{{ __('fees.setup.head_from_month') }}</th><th scope="col">{{ __('fees.setup.head_to_month') }}</th></tr></thead>
                            <tbody>
                                @foreach ($enrolment['heads'] as $head)
                                    <tr><td>{{ $head['head'] }}</td><td>{{ $head['from'] }}</td><td>{{ $head['to'] === '' ? __('fees.setup.open_ended') : $head['to'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif

            @if ($enrolment['charges'] !== [])
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <caption class="text-left text-[15px] font-semibold">{{ __('fees.student.charges') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('fees.student.charge') }}</th>
                                <th scope="col">{{ __('fees.student.issued_on') }}</th>
                                <th scope="col">{{ __('fees.student.due_on') }}</th>
                                <th scope="col" class="text-right">{{ __('fees.student.amount') }}</th>
                                <th scope="col" class="text-right">{{ __('fees.student.owed') }}</th>
                                <th scope="col">{{ __('fees.student.status') }}</th>
                                @if ($canAdjust || $canWriteOff)
                                    <th scope="col"><span class="sr-only">{{ __('fees.student.charge_actions') }}</span></th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($enrolment['charges'] as $charge)
                                <tr>
                                    <td>{{ $charge['description'] }}</td>
                                    <td>{{ $charge['issued'] }}</td>
                                    <td>{{ $charge['due'] }}</td>
                                    <td class="text-right tabular-nums">
                                        {{ $charge['amount'] }}
                                        @if ($charge['takenOff'] !== null)
                                            {{-- What concessions, discounts, cancellations and write-offs took off it (pilot browser test, minor 13). --}}
                                            <span class="block text-muted text-[13px]">{{ $charge['takenOff'] }}</span>
                                        @endif
                                    </td>
                                    <td class="text-right tabular-nums">
                                        {{ $charge['owed'] }}
                                        @if ($charge['offer'] !== null)
                                            {{-- Owed at full price until the discount is earned (ruling C-10). --}}
                                            <span class="block text-muted text-[13px]">{{ $charge['offer'] }}</span>
                                        @endif
                                    </td>
                                    <td><span class="ui-pill ui-pill-{{ $charge['tone'] }}">{{ $charge['status'] }}</span></td>
                                    @if ($canAdjust || $canWriteOff)
                                        <td class="text-right whitespace-nowrap">
                                            @if ($charge['waiting'] !== null)
                                                <span class="ui-pill ui-pill-warn">{{ $charge['waiting'] }}</span>
                                            @else
                                                @if ($canAdjust && $charge['cancellable'])
                                                    <button type="button" class="ui-btn" wire:click="askCancel('{{ $charge['id'] }}')">{{ __('fees.cancel.action') }}</button>
                                                @endif
                                                @if ($canWriteOff && $charge['owing'])
                                                    <button type="button" class="ui-btn" wire:click="askWriteOff('{{ $charge['id'] }}')">{{ __('fees.writeoff.action') }}</button>
                                                @endif
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="m-0 font-semibold">{{ __('fees.student.charges_total', ['total' => $enrolment['owed']]) }}</p>
            @endif

            @if ($enrolment['period'] === '' && $enrolment['setUp'] === false)
                <p class="m-0 text-muted">{{ __('fees.calendar.missing') }}</p>
            @endif
        </section>
    @endforeach

    @if ($payments !== [])
        <section class="ui-panel flex flex-col gap-3" aria-labelledby="student-fees-payments">
            <h2 id="student-fees-payments" class="m-0 text-[18px]">{{ __('fees.student.payments') }}</h2>
            <div class="overflow-x-auto">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('fees.student.receipt') }}</th>
                            <th scope="col">{{ __('fees.student.received_on') }}</th>
                            <th scope="col">{{ __('fees.student.method') }}</th>
                            <th scope="col" class="text-right">{{ __('fees.student.paid') }}</th>
                            <th scope="col" class="text-right">{{ __('fees.student.allocated') }}</th>
                            <th scope="col" class="text-right">{{ __('fees.student.refunded') }}</th>
                            <th scope="col" class="text-right">{{ __('fees.student.advance') }}</th>
                            @if ($canRefund)
                                <th scope="col"><span class="sr-only">{{ __('fees.student.payment_actions') }}</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($payments as $payment)
                            <tr @class(['line-through text-muted' => $payment['voided']])>
                                <td>
                                    {{ $payment['receipt'] }}
                                    @if ($payment['voided'])
                                        <span class="ui-pill ui-pill-mute">{{ __('fees.student.voided') }}</span>
                                    @endif
                                </td>
                                <td>{{ $payment['received'] }}</td>
                                <td>{{ $payment['method'] }}@if ($payment['reference'] !== '') · {{ $payment['reference'] }}@endif</td>
                                <td class="text-right tabular-nums">{{ $payment['paid'] }}</td>
                                <td class="text-right tabular-nums">{{ $payment['allocated'] }}</td>
                                <td class="text-right tabular-nums">{{ $payment['refunded'] }}</td>
                                <td class="text-right tabular-nums">{{ $payment['advance'] }}</td>
                                @if ($canRefund)
                                    <td class="text-right whitespace-nowrap">
                                        @if ($payment['holds'])
                                            <button type="button" class="ui-btn" wire:click="askRefund('{{ $payment['line'] }}')">{{ __('fees.refund.action') }}</button>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="m-0 font-semibold">{{ __('fees.student.advance_total', ['total' => $advance]) }}</p>
        </section>
    @endif

    @if ($deposit['shown'] && ($deposit['deposits'] !== [] || $deposit['releases'] !== []))
        <section class="ui-panel flex flex-col gap-3" aria-labelledby="student-fees-deposits">
            <h2 id="student-fees-deposits" class="m-0 text-[18px]">{{ __('fees.student.deposits.title') }}</h2>
            @if ($deposit['deposits'] !== [])
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('fees.student.deposits.number') }}</th>
                                <th scope="col">{{ __('fees.student.deposits.kind_label') }}</th>
                                <th scope="col">{{ __('fees.student.deposits.date') }}</th>
                                <th scope="col">{{ __('fees.student.deposits.method') }}</th>
                                <th scope="col" class="text-right">{{ __('fees.student.deposits.amount') }}</th>
                                <th scope="col">{{ __('fees.student.deposits.status_label') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('fees.student.deposits.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($deposit['deposits'] as $row)
                                <tr wire:key="deposit-{{ $row['id'] }}" @class(['line-through text-muted' => $row['voided']])>
                                    <td>{{ $row['number'] }}</td>
                                    <td>{{ $row['kind'] }}</td>
                                    <td>{{ $row['date'] }}</td>
                                    <td>{{ $row['method'] }}</td>
                                    <td class="text-right tabular-nums">{{ $row['amount'] }}</td>
                                    <td><span @class(['ui-pill', 'ui-pill-good' => ! $row['voided'], 'ui-pill-mute' => $row['voided']])>{{ $row['status'] }}</span></td>
                                    <td class="text-right whitespace-nowrap">
                                        @if ($row['printUrl'] !== null)
                                            <a href="{{ $row['printUrl'] }}" class="ui-btn" target="_blank" rel="noopener">{{ __('fees.student.deposits.print') }}</a>
                                        @endif
                                        @if ($row['canVoid'])
                                            <button type="button" class="ui-btn" wire:click="askVoidDeposit('{{ $row['id'] }}')">{{ __('fees.student.deposits.void') }}</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if ($deposit['releases'] !== [])
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <caption class="text-left text-[15px] font-semibold">{{ __('fees.student.deposits.releases') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('fees.student.deposits.asked_on') }}</th>
                                <th scope="col" class="text-right">{{ __('fees.student.release.refund') }}</th>
                                <th scope="col" class="text-right">{{ __('fees.student.release.damages') }}</th>
                                <th scope="col" class="text-right">{{ __('fees.student.release.fees') }}</th>
                                <th scope="col">{{ __('fees.student.deposits.status_label') }}</th>
                                <th scope="col">{{ __('fees.student.deposits.refund_no') }}</th>
                                <th scope="col">{{ __('fees.student.release.reason') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($deposit['releases'] as $row)
                                <tr>
                                    <td>{{ $row['asked'] }}</td>
                                    <td class="text-right tabular-nums">{{ $row['refund'] }}</td>
                                    <td class="text-right tabular-nums">{{ $row['damages'] }}</td>
                                    <td class="text-right tabular-nums">{{ $row['fees'] }}</td>
                                    <td>
                                        <span class="ui-pill ui-pill-mute">{{ $row['status'] }}</span>
                                        @if ($row['rejectedBecause'] !== null)
                                            <span class="block text-muted">{{ __('fees.student.deposits.rejected_because', ['reason' => $row['rejectedBecause']]) }}</span>
                                        @endif
                                    </td>
                                    <td>{{ $row['number'] }}</td>
                                    <td>{{ $row['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    @if ($asking === 'void_deposit' && $deposit['asked'] !== null)
        <x-ui::confirm-dialog :message="__('fees.student.deposits.void_confirm', $deposit['asked'])" :warning="__('fees.student.deposits.void_warning')" :reason="true" :danger="true"
            confirm="confirmVoidDeposit" cancel="stopAsking" :confirm-label="__('fees.student.deposits.void_label')">
            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror
        </x-ui::confirm-dialog>
    @endif

    @if ($asking === 'cancel' && $asked !== null)
        <x-ui::confirm-dialog :message="__('fees.cancel.confirm', ['charge' => $asked['description'], 'owed' => $asked['owed']])" :warning="__('fees.cancel.warning')" :reason="true" :danger="true"
            confirm="confirmCancel" cancel="stopAsking" :confirm-label="__('fees.cancel.confirm_label')">
            @if ($asked['months'] !== [])
                <x-ui::field.select name="cancelFrom" :label="__('fees.cancel.from')" :options="$asked['months']" :placeholder="__('fees.cancel.whole')" :hint="__('fees.cancel.from_hint')" />
            @endif
            <x-ui::field.money name="cancelAmount" :label="__('fees.cancel.amount')" :hint="__('fees.cancel.amount_hint')" />
            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror
        </x-ui::confirm-dialog>
    @endif

    @if ($asking === 'refund' && $askedLine !== null)
        <x-ui::confirm-dialog :message="__('fees.refund.confirm', ['receipt' => $askedLine['receipt'], 'held' => $askedLine['advance']])" :warning="__('fees.refund.warning')" :reason="true"
            confirm="confirmRefund" cancel="stopAsking" :confirm-label="__('fees.refund.confirm_label')">
            <x-ui::field.money name="refundAmount" :label="__('fees.refund.amount')" required />
            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror
        </x-ui::confirm-dialog>
    @endif

    @if ($asking === 'write_off' && $asked !== null)
        <x-ui::confirm-dialog :message="__('fees.writeoff.confirm', ['charge' => $asked['description'], 'owed' => $asked['owed']])" :warning="__('fees.writeoff.warning')" :reason="true" :danger="true"
            confirm="confirmWriteOff" cancel="stopAsking" :confirm-label="__('fees.writeoff.confirm_label')">
            <x-ui::field.money name="writeOffAmount" :label="__('fees.writeoff.amount')" required />
            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror
        </x-ui::confirm-dialog>
    @endif
</div>
