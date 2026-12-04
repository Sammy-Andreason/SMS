{{--
    One journal (Journals\Show): its facts, the link to its source document (or a note that there is none to open),
    who posted it and when, the journal it reverses or that reverses it, then its lines with their totals. Reverse,
    with its confirm dialog and reason, on a manual journal not yet reversed ($mayReverse).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ledger.journals.title')" :title="$journal->journal_no" :subtitle="$journal->description">
        <x-slot:actions>
            @if ($mayReverse)
                <button type="button" class="ui-btn ui-btn-danger" wire:click="askReverse">{{ __('ledger.reverse.button') }}</button>
            @endif
            <a href="{{ route('ledger.journals', ['school' => $school]) }}" class="ui-btn">{{ __('ledger.journal.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($asking === 'reverse')
        <x-ui::confirm-dialog :message="__('ledger.reverse.confirm', ['journal' => $journal->journal_no])" :warning="__('ledger.reverse.warning')"
            reason danger confirm="confirmReverse" cancel="stopAsking" :confirm-label="__('ledger.reverse.button')" />
    @endif

    <dl class="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
        <div><dt class="text-muted">{{ __('ledger.general.date') }}</dt><dd>{{ $date }}</dd></div>
        <div><dt class="text-muted">{{ __('ledger.journals.kind') }}</dt><dd>{{ $kind }}</dd></div>
        <div>
            <dt class="text-muted">{{ __('ledger.journals.source') }}</dt>
            <dd>
                {{ $source }}
                @if ($sourceLink !== null)
                    <a href="{{ $sourceLink['url'] }}" class="ml-2 underline">{{ $sourceLink['label'] }}</a>
                @else
                    <span class="ml-2 text-muted">{{ __('ledger.journal.no_source_link') }}</span>
                @endif
            </dd>
        </div>
        <div>
            <dt class="text-muted">{{ __('ledger.journal.posted') }}</dt>
            <dd>{{ __('ledger.journal.posted_by', ['who' => $postedBy ?? __('ledger.journal.posted_by_system'), 'when' => $postedAt]) }}</dd>
        </div>
    </dl>

    @if ($reverses !== null)
        <p class="ui-note m-0">
            <a href="{{ route('ledger.journals.show', ['school' => $school, 'journal' => $reverses->id]) }}" class="underline">{{ __('ledger.journal.reverses', ['journal' => $reverses->journal_no]) }}</a>
        </p>
    @endif
    @if ($reversedBy !== null)
        <p class="ui-note m-0">
            <a href="{{ route('ledger.journals.show', ['school' => $school, 'journal' => $reversedBy->id]) }}" class="underline">{{ __('ledger.journal.reversed_by', ['journal' => $reversedBy->journal_no]) }}</a>
        </p>
    @endif

    <div class="ui-table-wrap">
        <table class="ui-table">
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
                @foreach ($journal->lines as $line)
                    <tr wire:key="line-{{ $line->id }}">
                        <td>{{ $line->account->label() }}</td>
                        <td>{{ $line->party_id === null ? '' : ($partyNames[$line->party_id] ?? '') }}</td>
                        <td>{{ $line->memo }}</td>
                        <td class="text-right tabular-nums">{{ $line->debit_amount->isZero() ? '' : $line->debit_amount->format() }}</td>
                        <td class="text-right tabular-nums">{{ $line->credit_amount->isZero() ? '' : $line->credit_amount->format() }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="font-semibold">
                    <td colspan="3">{{ __('ledger.trial.total') }}</td>
                    <td class="text-right tabular-nums">{{ $debits->format() }}</td>
                    <td class="text-right tabular-nums">{{ $credits->format() }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
