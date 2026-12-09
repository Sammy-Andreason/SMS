{{--
    A manual journal (JournalDrafts\Form). While it is a draft ($editable): its date and description, the line grid
    with its running totals, and, when a line is on a control account ($control) or a reason is saved, the reason for
    the principal; Save draft, and Post (disabled until debits and credits agree) or Send for approval. Once it is no
    longer a draft: its state, its lines read only, and Post (approved), Copy to a new draft (rejected) or the link to
    its journal (posted). A draft, a waiting or an approved one offers Discard, with its confirm dialog and reason.
--}}
<x-ui::form-page :eyebrow="__('ledger.books.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('ledger.manual.back')">
    <x-ui::flash />

    @if ($asking === 'discard')
        <x-ui::confirm-dialog :message="__('ledger.manual.discard_confirm')" reason danger confirm="confirmDiscard" cancel="stopAsking" :confirm-label="__('ledger.manual.discard')" />
    @endif

    @if ($editable)
        <x-ui::form submit="save" :submit-label="__('ledger.manual.save')">
            <x-ui::field.date name="entryDate" :label="__('ledger.general.date')" required />
            <x-ui::field.text name="description" :label="__('ledger.manual.description')" required />
            @if ($control || $overrideReason !== '')
                <p class="ui-note ui-note-warn m-0 md:col-span-2" role="status">{{ __('ledger.manual.control_note') }}</p>
                @if ($tied)
                    <p class="ui-note ui-note-warn m-0 md:col-span-2" role="status">{{ __('ledger.manual.tied_warning') }}</p>
                @endif
                <x-ui::field.textarea name="overrideReason" :label="__('ledger.manual.override_reason')" :hint="__('ledger.manual.override_reason_hint')" full />
            @endif

            <div class="flex flex-col gap-2 md:col-span-2">
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <caption class="sr-only">{{ __('ledger.manual.lines') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('ledger.books.account') }}</th>
                                <th scope="col">{{ __('ledger.manual.side') }}</th>
                                <th scope="col" class="text-right">{{ __('ledger.manual.amount') }}</th>
                                <th scope="col">{{ __('ledger.journal.memo') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('ledger.manual.remove_line') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $index => $line)
                                <tr wire:key="line-{{ $line['key'] }}">
                                    <td class="min-w-[220px]">
                                        <select class="ui-input" aria-label="{{ __('ledger.manual.line_account', ['line' => $index + 1]) }}" wire:model.live="lines.{{ $index }}.account"
                                            @error('lines.'.$index.'.account') aria-invalid="true" @enderror>
                                            <option value="">{{ __('ui.form.choose') }}</option>
                                            @foreach ($accountOptions as $id => $label)
                                                <option value="{{ $id }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        @error('lines.'.$index.'.account')
                                            <span class="ui-error" role="alert">{{ $message }}</span>
                                        @enderror
                                        @isset($partyOptions[$index])
                                            <input type="search" class="ui-input mt-1" autocomplete="off" placeholder="{{ __('ledger.manual.find_party') }}"
                                                aria-label="{{ __('ledger.manual.line_find', ['line' => $index + 1]) }}" wire:model.live.debounce.300ms="lines.{{ $index }}.find">
                                            <select class="ui-input mt-1" aria-label="{{ __('ledger.manual.line_party', ['line' => $index + 1]) }}" wire:model="lines.{{ $index }}.party">
                                                <option value="">{{ __('ledger.manual.choose_party') }}</option>
                                                @foreach ($partyOptions[$index] as $id => $label)
                                                    <option value="{{ $id }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            @if ($partyOptions[$index] === [] && trim($line['find']) !== '')
                                                <span class="ui-hint">{{ __('ledger.manual.party_none_found') }}</span>
                                            @endif
                                        @endisset
                                    </td>
                                    <td>
                                        <select class="ui-input" aria-label="{{ __('ledger.manual.line_side', ['line' => $index + 1]) }}" wire:model.live="lines.{{ $index }}.side">
                                            @foreach ($sideOptions as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td>
                                        <input type="text" class="ui-input text-right tabular-nums" inputmode="decimal" autocomplete="off"
                                            aria-label="{{ __('ledger.manual.line_amount', ['line' => $index + 1]) }}" wire:model.live.blur="lines.{{ $index }}.amount"
                                            @error('lines.'.$index.'.amount') aria-invalid="true" @enderror>
                                        @error('lines.'.$index.'.amount')
                                            <span class="ui-error" role="alert">{{ $message }}</span>
                                        @enderror
                                    </td>
                                    <td>
                                        <input type="text" class="ui-input" autocomplete="off" aria-label="{{ __('ledger.manual.line_memo', ['line' => $index + 1]) }}" wire:model="lines.{{ $index }}.memo">
                                    </td>
                                    <td>
                                        <button type="button" class="ui-btn ui-btn-sm" wire:click="removeLine({{ $index }})">{{ __('ledger.manual.remove_line') }}</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="font-semibold">
                                <td colspan="2">{{ __('ledger.manual.totals', ['debit' => $totals['debit'], 'credit' => $totals['credit']]) }}</td>
                                <td colspan="3" aria-live="polite">
                                    @if ($totals['unreadable'])
                                        <span class="ui-pill ui-pill-warn">{{ __('ui.money.totals_leave_out') }}</span>
                                    @elseif ($totals['balanced'])
                                        <span class="ui-pill ui-pill-good">{{ __('ledger.manual.balanced') }}</span>
                                    @elseif (! $totals['empty'])
                                        <span class="ui-pill ui-pill-warn">{{ __('ledger.manual.difference', ['amount' => $totals['difference']]) }}</span>
                                    @endif
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                @error('lines')
                    <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
                @enderror
                <div>
                    <button type="button" class="ui-btn ui-btn-sm" wire:click="addLine">{{ __('ledger.manual.add_line') }}</button>
                </div>
            </div>

            <x-slot:secondary>
                @if ($offerDiscard)
                    <button type="button" class="ui-btn ui-btn-danger" wire:click="askDiscard">{{ __('ledger.manual.discard') }}</button>
                @endif
                @if ($offerSubmit)
                    <button type="button" class="ui-btn" wire:click="submit" @disabled(! $totals['balanced'])>{{ __('ledger.manual.submit') }}</button>
                @endif
                @if ($offerPost)
                    <button type="button" class="ui-btn" wire:click="post" @disabled(! $totals['balanced'])>{{ __('ledger.manual.post') }}</button>
                @endif
            </x-slot:secondary>
        </x-ui::form>
    @else
        <div class="flex flex-col gap-4">
            @if ($status === \App\Modules\Ledger\JournalDraftStatus::Submitted)
                <p class="ui-note ui-note-warn m-0" role="status">{{ __('ledger.manual.state.submitted') }}</p>
            @elseif ($status === \App\Modules\Ledger\JournalDraftStatus::Approved)
                <p class="ui-note ui-note-good m-0" role="status">{{ __('ledger.manual.state.approved') }}</p>
            @elseif ($status === \App\Modules\Ledger\JournalDraftStatus::Rejected)
                <div class="ui-note ui-note-bad m-0" role="status">
                    <p class="m-0">{{ __('ledger.manual.state.rejected') }}</p>
                    <p class="m-0">{{ __('ledger.manual.state.rejected_reason', ['reason' => $draft?->decision_reason ?? '']) }}</p>
                </div>
            @elseif ($status === \App\Modules\Ledger\JournalDraftStatus::Discarded)
                <div class="ui-note m-0" role="status">
                    <p class="m-0">{{ __('ledger.manual.state.discarded') }}</p>
                    @if (is_string($discardReason))
                        <p class="m-0">{{ __('ledger.manual.state.discarded_reason', ['reason' => $discardReason]) }}</p>
                    @endif
                </div>
            @elseif ($journal !== null)
                <p class="ui-note ui-note-good m-0" role="status">
                    <a href="{{ route('ledger.journals.show', ['school' => $school, 'journal' => $journal->id]) }}" class="underline">{{ __('ledger.manual.state.posted', ['journal' => $journal->journal_no]) }}</a>
                </p>
            @endif

            <dl class="m-0 grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
                <div><dt class="text-muted">{{ __('ledger.general.date') }}</dt><dd class="m-0">{{ $date }}</dd></div>
                @if ($draft?->override_reason !== null)
                    <div><dt class="text-muted">{{ __('ledger.manual.override_reason') }}</dt><dd class="m-0">{{ $draft->override_reason }}</dd></div>
                @endif
            </dl>

            <div class="ui-table-wrap">
                <table class="ui-table">
                    <caption class="sr-only">{{ __('ledger.manual.lines') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('ledger.books.account') }}</th>
                            <th scope="col">{{ __('ledger.general.party') }}</th>
                            <th scope="col">{{ __('ledger.journal.memo') }}</th>
                            <th scope="col" class="text-right">{{ __('ledger.trial.debit') }}</th>
                            <th scope="col" class="text-right">{{ __('ledger.trial.credit') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($readLines as $index => $line)
                            <tr wire:key="read-{{ $index }}">
                                <td>{{ $line['account'] }}</td>
                                <td>{{ $line['party'] }}</td>
                                <td>{{ $line['memo'] }}</td>
                                <td class="text-right tabular-nums">{{ $line['debit'] }}</td>
                                <td class="text-right tabular-nums">{{ $line['credit'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror

            <div class="flex justify-end gap-2">
                @if ($offerDiscard)
                    <button type="button" class="ui-btn ui-btn-danger" wire:click="askDiscard">{{ __('ledger.manual.discard') }}</button>
                @endif
                @if ($status === \App\Modules\Ledger\JournalDraftStatus::Rejected)
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="copy">{{ __('ledger.manual.copy') }}</button>
                @endif
                @if ($offerPost)
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="post">{{ __('ledger.manual.post') }}</button>
                @endif
            </div>
        </div>
    @endif
</x-ui::form-page>
