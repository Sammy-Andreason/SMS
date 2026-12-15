{{--
    Student opening balances (Livewire\OpeningBalances): locked once the switch-over month is closed ($locked); else
    the form for one student, and the import (template, upload, its state polled while a job works, its errors by row,
    or its summary and Import behind a confirm). Then the entries made, an opening deposit with Void for whoever may
    void it now ($voidable), through the kit's void dialog.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.opening.title')"
        :subtitle="$switchOver === null ? __('fees.opening.subtitle_no_books') : __('fees.opening.subtitle', ['date' => $switchOver->format('j M Y')])">
        @if (! $locked)
            <x-slot:actions>
                <button type="button" class="ui-btn" wire:click="downloadTemplate">{{ __('fees.opening.import.template') }}</button>
            </x-slot:actions>
        @endif
    </x-ui::page-header>
    <x-fees::setup.tabs current="opening" :fees-on="$feesOn" />

    <x-ui::flash />

    @if ($locked)
        <section class="ui-panel flex flex-col gap-3">
            <p class="ui-note ui-note-warn m-0" role="status">{{ __('fees.opening.locked') }}</p>
            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror
        </section>
    @else
        <div class="ui-panel">
            <h2 class="mt-0 mb-1 text-[18px]">{{ __('fees.opening.form_title') }}</h2>
            <p class="mt-0 mb-4 text-muted">{{ __('fees.opening.form_intro') }}</p>
            <x-ui::form submit="save" :submit-label="__('fees.opening.save')">
                <x-ui::field.text name="admissionNo" :label="__('fees.opening.admission_no')" required />
                <x-ui::field.select name="kind" :label="__('fees.opening.kind_label')" :options="$kindOptions" :placeholder="false" live required />
                <x-ui::field.money name="amount" :label="__('fees.opening.amount')" required />
                @if ($kind === 'arrears')
                    <x-ui::field.date name="originalDueOn" :label="__('fees.opening.original_due_on')" :hint="__('fees.opening.original_due_on_hint')" required />
                    <x-ui::field.text name="description" :label="__('fees.opening.description')" required />
                @endif
                <x-ui::field.toggle name="notBilled" :label="__('fees.opening.not_billed')" :hint="__('fees.opening.not_billed_hint')" />
            </x-ui::form>
        </div>

        <div class="ui-panel flex flex-col gap-3">
            <h2 class="m-0 text-[18px]">{{ __('fees.opening.import.title') }}</h2>
            <p class="m-0 text-muted">{{ __('fees.opening.import.hint', ['max' => \App\Modules\Fees\Import\OpeningSheetReader::MAX_ROWS]) }}</p>
            <x-ui::form submit="checkFile" :submit-label="__('fees.opening.import.upload')">
                <x-ui::field.upload wire:model="file" :label="__('fees.opening.import.file')" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required full />
            </x-ui::form>
        </div>
    @endif

    @if ($import !== null)
        <section class="ui-panel flex flex-col gap-4" aria-live="polite" @if ($import->status->inProgress()) wire:poll.5s @endif wire:key="opening-import-{{ $import->id }}">
            @if ($import->status->inProgress())
                <p class="ui-note m-0" role="status">{{ __($import->status === \App\Modules\Fees\OpeningImportStatus::Committing ? 'fees.opening.import.committing' : 'fees.opening.import.validating') }}</p>
            @elseif ($import->status === \App\Modules\Fees\OpeningImportStatus::Committed)
                <p class="ui-note ui-note-good m-0" role="status">{{ trans_choice('fees.opening.import.committed', $import->tally('students'), ['count' => $import->tally('students')]) }}</p>
            @elseif ($import->status === \App\Modules\Fees\OpeningImportStatus::Failed)
                <p class="ui-note ui-note-bad m-0" role="alert">{{ __('fees.opening.import.failed') }}</p>
            @elseif ($import->isReady())
                <p class="ui-note m-0" role="status">{{ __('fees.opening.import.ready') }}</p>
                <p class="m-0">{{ __('fees.opening.import.summary', ['students' => $import->tally('students'), 'arrears' => $import->tally('arrears'), 'owed' => $import->total('owed')->format(), 'credits' => $import->tally('credits'), 'credit' => $import->total('credit')->format(), 'deposits' => $import->tally('deposits'), 'deposit' => $import->total('deposit')->format()]) }}</p>
                @error('formError')
                    <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
                @enderror
                <div>
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="askCommit">{{ trans_choice('fees.opening.import.commit', $import->tally('students'), ['count' => $import->tally('students')]) }}</button>
                </div>
            @endif

            @if ($errorRows !== [])
                <h3 class="m-0 text-[16px]">{{ __('fees.opening.import.errors') }}</h3>
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('fees.opening.import.row') }}</th>
                                <th scope="col">{{ __('fees.opening.import.messages') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($errorRows as $row => $messages)
                                <tr wire:key="opening-error-{{ $row }}">
                                    <td>{{ $row }}</td>
                                    <td>
                                        <ul class="m-0 flex list-none flex-col gap-1 p-0">
                                            @foreach ($messages as $message)
                                                <li>{{ $message }}</li>
                                            @endforeach
                                        </ul>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($moreErrors > 0)
                    <p class="m-0 text-muted">{{ __('fees.opening.import.more', ['count' => $moreErrors]) }}</p>
                @endif
            @endif
        </section>
    @endif

    @if ($confirming && $import?->isReady())
        <x-ui::confirm-dialog :message="__('fees.opening.import.commit_confirm', ['count' => $import->tally('students')])" confirm="confirmImport" cancel="cancelCommit"
            :confirm-label="trans_choice('fees.opening.import.commit', $import->tally('students'), ['count' => $import->tally('students')])" />
    @endif

    <section class="ui-panel flex flex-col gap-3" aria-labelledby="opening-entries">
        <h2 id="opening-entries" class="m-0 text-[18px]">{{ __('fees.opening.entries') }}</h2>
        @if ($import?->status->inProgress())
            <p class="m-0 text-muted">{{ __('fees.opening.entries_after_import') }}</p>
        @elseif ($entries === [])
            <p class="m-0 text-muted">{{ __('fees.opening.no_entries') }}</p>
        @else
            <div class="ui-table-wrap">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('fees.opening.admission_no') }}</th>
                            <th scope="col">{{ __('fees.opening.student') }}</th>
                            <th scope="col">{{ __('fees.opening.kind_label') }}</th>
                            <th scope="col" class="text-right">{{ __('fees.opening.amount') }}</th>
                            <th scope="col">{{ __('fees.opening.due_or_number') }}</th>
                            <th scope="col"><span class="sr-only">{{ __('fees.opening.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $index => $entry)
                            <tr wire:key="opening-entry-{{ $index }}">
                                <td>{{ $entry['admission_no'] }}</td>
                                <td>{{ $entry['student'] }}</td>
                                <td>{{ $kinds[$entry['kind']] }}@if ($entry['voided']) <span class="ui-pill ui-pill-mute">{{ __('fees.opening.voided') }}</span>@endif@if ($entry['cancelled']) <span class="ui-pill ui-pill-mute">{{ __('fees.opening.cancelled') }}</span>@endif</td>
                                <td class="text-right tabular-nums">{{ $entry['amount']->format() }}</td>
                                <td>
                                    @if ($entry['payment_id'] !== null && $canSeePayments)
                                        <a href="{{ route('fees.payments.receipt', ['school' => $school, 'payment' => $entry['payment_id']]) }}">{{ $entry['number'] }}</a>
                                    @else
                                        {{ $entry['due_on']?->format('j M Y') ?? $entry['number'] }}
                                    @endif
                                </td>
                                <td class="text-right">
                                    @if ($entry['deposit_id'] !== null && isset($voidable[$entry['deposit_id']]))
                                        <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askVoidOf(@js($entry['deposit_id']))">{{ __('fees.opening.void') }}</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui::void-dialog :asking="$asking" :message="$voidConfirm" :label="__('fees.opening.void')" />
            @if (count($entries) === \App\Modules\Fees\Livewire\OpeningBalances::SHOWN)
                <p class="m-0 text-muted">{{ __('fees.opening.entries_more', ['count' => \App\Modules\Fees\Livewire\OpeningBalances::SHOWN]) }}</p>
            @endif
        @endif
    </section>
</div>
