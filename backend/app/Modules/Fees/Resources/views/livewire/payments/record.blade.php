{{--
    The payment form (design 7.4; Payments\Record), keyboard first: the search box is focused on open, arrows and
    Enter choose a student; the siblings sit under the student's charges, before the fields; Tab goes amount,
    method, journal number, date, account; Enter anywhere in the form is Save and print. The amount, the parts and
    the allocation reach the server as each field is left (.live.blur), so what is shown is what is saved. The
    receipt prints from a hidden frame (wire:ignore, so a render never drops its src; print() returns once the print
    dialog closes), and the search is focused again for the next payment. The account last used for each method is
    remembered by this browser only (a convenience; the server checks it).
--}}
<div class="flex flex-col gap-5"
    x-data="{
        key(method) { return 'sms.fees.deposit.{{ $school }}.' + method },
        remembered(method) { try { return localStorage.getItem(this.key(method)) } catch (e) { return null } },
        remember(method, account) { try { localStorage.setItem(this.key(method), account) } catch (e) {} },
        printFrame(frame) { if (! frame.getAttribute('src')) { return } try { frame.contentWindow.focus(); frame.contentWindow.print() } catch (e) { window.open(frame.src, '_blank') } document.getElementById('payment-search')?.focus() },
        useRemembered(method) { if ({{ $lineBankFixed ? 'true' : 'false' }}) { return } const account = this.remembered(method); if (account && account !== $wire.depositAccount) { $wire.set('depositAccount', account) } },
    }"
    x-init="useRemembered($wire.method)"
    x-on:payment-saved.window="remember($event.detail.method, $event.detail.account)"
    x-on:payment-form-reset.window="$nextTick(() => document.getElementById('payment-search')?.focus())"
    x-on:payment-student-chosen.window="$nextTick(() => document.getElementById('amount')?.focus())"
    x-on:receipt-print.window="$refs.printer.src = $event.detail.url">
    <x-ui::page-header :eyebrow="__('fees.payments.eyebrow')" :title="__('fees.payments.record.title')" :subtitle="$lineBankFixed ? __('fees.payments.record.intro_from_line') : __('fees.payments.record.intro')" />

    <x-ui::flash />
    @if ($saved !== null)
        <p class="m-0"><a href="{{ $saved['url'] }}" class="font-semibold text-accent hover:underline">{{ __('fees.payments.record.open_receipt', ['receipt' => $saved['receipt']]) }}</a></p>
    @endif

    {{-- Prints the receipt just saved; a PDF viewer needs a frame with a size, so it is kept off screen. --}}
    <iframe wire:ignore x-ref="printer" title="{{ __('fees.receipt.title') }}" aria-hidden="true" tabindex="-1"
        style="position: absolute; left: -10000px; top: 0; width: 600px; height: 800px; border: 0;"
        x-on:load="printFrame($el)"></iframe>

    @if ($lineDone !== null)
        {{-- Opened from a statement line matched already (the browser's Back after a save from it): no second save from it (live re-test N9). --}}
        <section class="ui-panel flex flex-col gap-3" role="status">
            <p class="m-0 font-semibold">{{ __('ui.bank_line.done') }}</p>
            <p class="m-0"><a href="{{ $lineDone }}" class="ui-btn">{{ __('ui.bank_line.back') }}</a></p>
        </section>
    @else
    <section class="ui-panel flex flex-col gap-3">
        @if ($studentId === null)
            <label class="ui-label" for="payment-search">{{ __('fees.payments.record.search') }}</label>
            <input type="search" id="payment-search" class="ui-input" autofocus autocomplete="off"
                placeholder="{{ __('fees.payments.record.search_placeholder') }}"
                role="combobox" aria-controls="payment-search-results" aria-expanded="{{ $found === [] ? 'false' : 'true' }}"
                @if ($found !== []) aria-activedescendant="payment-found-{{ $highlight }}" @endif
                wire:model.live.debounce.150ms="search"
                wire:keydown.enter.prevent="chooseHighlighted"
                wire:keydown.arrow-down.prevent="moveHighlight(1)"
                wire:keydown.arrow-up.prevent="moveHighlight(-1)">
            @error('search')
                <span class="ui-error" role="alert">{{ $message }}</span>
            @enderror
            @if ($found !== [])
                <ul id="payment-search-results" role="listbox" class="m-0 flex list-none flex-col gap-1 p-0">
                    @foreach ($found as $index => $student)
                        <li id="payment-found-{{ $index }}" role="option" aria-selected="{{ $index === $highlight ? 'true' : 'false' }}" wire:key="found-{{ $student->id }}"
                            @class(['cursor-pointer rounded px-2 py-1', 'bg-accent/10 font-semibold' => $index === $highlight])
                            wire:click="choose(@js($student->id))">
                            {{ $student->fullName() }} · {{ $student->admission_no }}
                        </li>
                    @endforeach
                </ul>
            @elseif (trim($search) !== '')
                <p class="m-0 text-muted">{{ __('fees.payments.record.no_results') }}</p>
            @endif
        @else
            @foreach ($students as $row)
                <div class="flex flex-col gap-1" wire:key="charges-{{ $row['id'] }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="m-0 text-[18px]">{{ $row['name'] }}</h2>
                        <span class="ui-pill ui-pill-mute">{{ $row['admissionNo'] }}</span>
                        <span class="text-muted">{{ __('fees.payments.record.owed_total', ['total' => $row['owed']]) }}@if ($row['owedHint'] !== null) · {{ $row['owedHint'] }}@endif</span>
                        @if ($row['held'] !== null)
                            <span class="text-muted">{{ __('fees.payments.record.held', ['amount' => $row['held']]) }}</span>
                        @endif
                    </div>
                    @if ($row['charges'] === [])
                        <p class="m-0 text-muted">{{ __('fees.payments.record.no_charges') }}</p>
                    @else
                        <ul class="m-0 list-none p-0 text-[13px]">
                            @foreach ($row['charges'] as $charge)
                                <li>{{ $charge['description'] }} · {{ __('fees.payments.record.due_on', ['date' => $charge['due']]) }} · {{ $charge['owed'] }}@if ($charge['writeOff'] !== null) · <span class="text-warn">{{ $charge['writeOff'] }}</span>@endif</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endforeach
            @if ($siblings !== [])
                <fieldset class="m-0 flex flex-col gap-1 border-0 p-0">
                    <legend class="ui-label">{{ __('fees.payments.record.siblings') }}</legend>
                    <span class="ui-hint">{{ __('fees.payments.record.siblings_hint') }}</span>
                    @foreach ($siblings as $sibling)
                        <label class="flex items-center gap-2 text-[13px]" wire:key="sibling-{{ $sibling->id }}">
                            <input type="checkbox" class="size-4 accent-accent" value="{{ $sibling->id }}" wire:model.live="ticked">
                            {{ $sibling->fullName() }} · {{ $sibling->admission_no }}
                        </label>
                    @endforeach
                </fieldset>
            @endif
            <div>
                <button type="button" class="ui-btn ui-btn-sm" wire:click="changeStudent">{{ __('fees.payments.record.change_student') }}</button>
            </div>
        @endif
    </section>

    @if ($studentId !== null)
        <div class="ui-panel">
            {{-- From a statement line, Save: the receipt is printed from the Reconcile screen that follows (live re-test N7). --}}
            <x-ui::form submit="save" :submit-label="$lineBankFixed ? __('ui.form.save') : __('fees.payments.record.save')">
                <x-ui::field.money name="amount" :label="__('fees.payments.record.amount')" modifier=".live.blur" required />
                <x-ui::field.select name="method" :label="__('fees.payments.record.method')" :options="$methodOptions" :placeholder="false" live required
                    x-on:change="$nextTick(() => useRemembered($event.target.value))" />
                @if ($needsReference)
                    <div class="flex flex-col gap-1">
                        <x-ui::field.text name="bankRef" :label="$isCheque ? __('fees.payments.record.reference_cheque') : __('fees.payments.record.reference')" autocomplete="off" required wire:blur="checkReference" />
                        @foreach ($warnings as $warning)
                            <p class="ui-note ui-note-warn m-0" role="status">{{ $warning }}</p>
                        @endforeach
                        {{-- The number is on a security deposit: the fees and the deposit may be one transfer (R22). --}}
                        @if ($offerSameTransfer)
                            <x-ui::field.toggle name="sameTransfer" :label="__('fees.payments.record.same_transfer')" :hint="__('fees.payments.record.same_transfer_hint')" />
                        @endif
                    </div>
                @endif
                <x-ui::field.date name="receivedOn" :label="__('fees.payments.record.received_on')" required />
                {{-- From a statement line, its bank only: shown as words, not a field (live re-test N6, N8). --}}
                @if ($lineBankFixed)
                    <div class="flex flex-col gap-1">
                        <span class="ui-label">{{ __('fees.payments.record.deposit_account') }}</span>
                        <p class="m-0 font-semibold">{{ $lineBankName }}</p>
                        <span class="ui-hint">{{ __('ui.bank_line.from_line') }}</span>
                        @error('depositAccount')
                            <span class="ui-error" role="alert">{{ $message }}</span>
                        @enderror
                    </div>
                @else
                    <x-ui::field.select name="depositAccount" :label="__('fees.payments.record.deposit_account')" :options="$accountOptions" live required />
                @endif
                <x-ui::field.post-on-today :offer="$offerPostOnToday" :label="__('fees.payments.record.post_on_today')" :hint="__('fees.payments.record.post_on_today_hint')" />


                <fieldset class="m-0 flex flex-col gap-3 border-0 p-0 md:col-span-2">
                    <legend class="ui-label">{{ __('fees.payments.record.allocation') }}</legend>
                    <span class="ui-hint">{{ __('fees.payments.record.allocation_hint') }}</span>
                    @foreach ($students as $row)
                        <div class="flex flex-col gap-1.5" wire:key="split-{{ $row['id'] }}">
                            @if ($several)
                                <label class="ui-label" for="share-{{ $row['id'] }}">{{ __('fees.payments.record.share', ['name' => $row['name']]) }}</label>
                                <input type="text" id="share-{{ $row['id'] }}" class="ui-input max-w-[200px] text-right tabular-nums" inputmode="decimal" autocomplete="off" wire:model.live.blur="shares.{{ $row['id'] }}">
                                @error('shares.'.$row['id'])
                                    <span class="ui-error" role="alert">{{ $message }}</span>
                                @enderror
                            @endif
                            @foreach ($row['charges'] as $charge)
                                <label class="flex flex-wrap items-center gap-2 text-[13px]" wire:key="split-{{ $row['id'] }}-{{ $charge['id'] }}">
                                    <input type="text" class="ui-input max-w-[160px] text-right tabular-nums" inputmode="decimal" autocomplete="off" wire:model.live.blur="split.{{ $row['id'] }}.{{ $charge['id'] }}">
                                    {{ __('fees.payments.record.on_charge', ['charge' => $charge['description'], 'owed' => $charge['owed']]) }}
                                </label>
                                @error('split.'.$row['id'].'.'.$charge['id'])
                                    <span class="ui-error" role="alert">{{ $message }}</span>
                                @enderror
                            @endforeach
                            @if ($row['advance'] !== null)
                                <p class="m-0 text-[13px] text-muted">{{ __('fees.payments.record.advance', ['amount' => $row['advance']]) }}</p>
                            @endif
                            @error('split.'.$row['id'])
                                <span class="ui-error" role="alert">{{ $message }}</span>
                            @enderror
                        </div>
                    @endforeach
                </fieldset>
                @if ($checkAmounts)
                    <p class="ui-note ui-note-warn m-0 md:col-span-2" role="status">{{ __('fees.payments.record.check_amounts') }}</p>
                @endif
            </x-ui::form>
        </div>
    @endif
    @endif
</div>
