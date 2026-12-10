{{--
    One bank's Reconcile screen (Reconcile\Account): the date range (`from`, and `to` chosen from the days its statements
    end on, $ends, or any day when it has none), Match now, and two lists side by side. Left, $sections of statement
    lines (matched, collapsed; proposed with Confirm and Not this; matched to a voided entry with Void match; unmatched
    with a tick, "Create the missing entry" links, `creates`, and Set aside when `mayAside`; set aside, greyed, with who,
    when and why and Undo set aside; before the books, greyed, with nothing to do). Right,
    $entries not yet cleared and $voided entries not cleared by their pair (those neither of whose pair has a match
    folded away), each with its source link and a tick when something is left of it. Under them the picked totals
    ($picked, then each tick's answer from pickTotals()), a part amount and Match. Ticks and buttons only
    when $mayReconcile. The kit's void dialog asks the reason for Not this and Void match ($voidConfirm), its confirm
    dialog the reason to set a line aside or put it back.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('banking.eyebrow')" :title="$bankName" :subtitle="__('banking.reconcile.intro')">
        <x-slot:actions>
            @if ($mayReconcile)
                <button type="button" class="ui-btn" wire:click="matchNow">{{ __('banking.reconcile.match_now') }}</button>
            @endif
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('banking.reconcile.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    <div class="flex flex-wrap items-end gap-4">
        <x-ui::field.date name="from" :label="__('banking.reconcile.from')" modifier=".live" />
        @if ($ends !== [])
            <x-ui::field.select name="to" :label="__('banking.reconcile.to')" :hint="__('banking.reconcile.to_hint')" :options="$ends" :placeholder="false" live />
        @else
            <x-ui::field.date name="to" :label="__('banking.reconcile.to')" modifier=".live" />
        @endif
    </div>

    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    {{-- One column on a phone that never grows past the screen (minmax(0,1fr)), two from lg up (live re-test N5). --}}
    <div class="grid grid-cols-[minmax(0,1fr)] gap-5 lg:grid-cols-2">
        <section class="flex flex-col gap-4" aria-labelledby="reconcile-statement">
            <h2 id="reconcile-statement" class="m-0 text-lg">{{ __('banking.reconcile.statement') }}</h2>

            @foreach (['unmatched' => __('banking.reconcile.section.unmatched'), 'proposed' => __('banking.reconcile.section.proposed'), 'stale' => __('banking.reconcile.section.stale'), 'matched' => __('banking.reconcile.section.matched'), 'set_aside' => __('banking.reconcile.section.set_aside'), 'before_books' => __('banking.reconcile.section.before_books')] as $section => $heading)
                @php($rows = $sections[$section])
                @if ($rows !== [])
                    <div class="flex flex-col gap-2">
                        <h3 class="m-0 text-base">{{ $heading }} ({{ count($rows) }})</h3>
                        @if ($section === 'before_books')
                            <p class="m-0 text-muted">{{ __('banking.reconcile.section.before_books_hint') }}</p>
                        @endif
                        @foreach ($rows as $row)
                            <div wire:key="line-{{ $row['id'] }}" @class(['ui-panel flex flex-col gap-2 p-3', 'text-muted opacity-70' => in_array($section, ['before_books', 'set_aside'], true)])>
                                @if ($section === 'matched')
                                    <details>
                                        <summary class="cursor-pointer">
                                            @include('banking::livewire.reconcile.line', ['row' => $row])
                                        </summary>
                                        @include('banking::livewire.reconcile.matches', ['row' => $row, 'mayReconcile' => $mayReconcile])
                                    </details>
                                @else
                                    <div class="flex items-start gap-3">
                                        @if ($section === 'unmatched' && $mayReconcile)
                                            <input type="checkbox" class="mt-1 size-4 accent-accent" aria-label="{{ __('banking.reconcile.pick_line', ['date' => $row['date'], 'description' => $row['description']]) }}" wire:model="statementPicks.{{ $row['id'] }}" x-on:change="if ($el.checked) { for (const id in $wire.statementPicks) { if (id !== @js($row['id'])) $wire.statementPicks[id] = false } } $wire.pickTotals().then(totals => $dispatch('reconcile-picked', totals))">
                                        @endif
                                        <div class="flex-1">@include('banking::livewire.reconcile.line', ['row' => $row])</div>
                                    </div>
                                    @if ($section === 'unmatched' && $row['matches'] !== [])
                                        <p class="m-0 text-muted">{{ __('banking.reconcile.left', ['amount' => $row['remaining']]) }}</p>
                                    @endif
                                    @include('banking::livewire.reconcile.matches', ['row' => $row, 'mayReconcile' => $mayReconcile])
                                    @if ($row['aside'] !== null)
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span>{{ $row['aside']['note'] }}</span>
                                            @if ($mayReconcile)
                                                <button type="button" class="ui-btn ui-btn-sm" wire:click="askUndoSetAside('{{ $row['aside']['id'] }}')">{{ __('banking.set_aside.undo') }}</button>
                                            @endif
                                        </div>
                                    @endif
                                    @if ($row['mayAside'])
                                        <div>
                                            <button type="button" class="ui-btn ui-btn-sm" wire:click="askSetAside('{{ $row['id'] }}')">{{ __('banking.set_aside.action') }}</button>
                                        </div>
                                    @endif
                                    @if ($row['creates'] !== [])
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="text-muted">{{ __('banking.reconcile.create_missing') }}</span>
                                            @foreach ($row['creates'] as $create)
                                                <a href="{{ $create['url'] }}" class="ui-btn ui-btn-sm">{{ $create['label'] }}</a>
                                            @endforeach
                                        </div>
                                    @endif
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            @endforeach

            @if (array_merge(...array_values($sections)) === [])
                <x-ui::empty-state :title="__('banking.reconcile.no_lines')" />
            @endif
        </section>

        <section class="flex flex-col gap-4" aria-labelledby="reconcile-books">
            <h2 id="reconcile-books" class="m-0 text-lg">{{ __('banking.reconcile.books') }}</h2>
            @include('banking::livewire.reconcile.entries', ['rows' => $entries, 'mayReconcile' => $mayReconcile, 'empty' => __('banking.reconcile.no_entries')])

            @if ($voided !== [])
                @php($others = array_values(array_filter($voided, fn (array $row): bool => ! $row['inPlay'])))
                <h3 class="m-0 text-base">{{ __('banking.reconcile.voided_entries') }}</h3>
                <p class="m-0 text-muted">{{ __('banking.reconcile.voided_entries_hint') }}</p>
                @include('banking::livewire.reconcile.entries', ['rows' => array_values(array_filter($voided, fn (array $row): bool => $row['inPlay'])), 'mayReconcile' => $mayReconcile, 'empty' => ''])
                @if ($others !== [])
                    <details>
                        <summary class="cursor-pointer text-muted">{{ trans_choice('banking.reconcile.voided_others', count($others), ['count' => count($others)]) }}</summary>
                        @include('banking::livewire.reconcile.entries', ['rows' => $others, 'mayReconcile' => $mayReconcile, 'empty' => ''])
                    </details>
                @endif
            @endif
        </section>
    </div>

    <section class="ui-panel flex flex-col gap-3 p-4" aria-labelledby="reconcile-complete">
        <h2 id="reconcile-complete" class="m-0 text-lg">{{ __('banking.reconcile.complete_title', ['day' => $reconciliation['day']]) }}</h2>
        @if ($reconciliation['figures'] === null)
            <p class="m-0 text-muted">{{ __('banking.reconcile.no_statement_on', ['day' => $reconciliation['day']]) }}</p>
        @else
            <p class="m-0 text-muted">{{ __('banking.reconcile.complete_intro') }}</p>
            <dl class="m-0 grid grid-cols-[minmax(0,max-content)_max-content] gap-x-6 gap-y-1">
                @foreach ($reconciliation['figures'] as $label => $amount)
                    <dt @class(['text-muted' => ! in_array($label, ['banking.reports.statement.books_adjusted', 'banking.reports.statement.statement_adjusted', 'banking.reports.statement.difference'], true)])>{{ __($label) }}</dt>
                    <dd class="m-0 text-right tabular-nums">{{ $amount }}</dd>
                @endforeach
            </dl>
        @endif
        @if ($reconciliation['standing'] !== null)
            <p class="m-0">{{ $reconciliation['standing'] }}</p>
            @if ($reconciliation['inDoubt'])
                <p class="ui-note ui-note-bad m-0" role="alert">{{ __('banking.reconcile.in_doubt') }}</p>
            @endif
        @endif
        @if ($mayReconcile && $reconciliation['figures'] !== null && ($reconciliation['standing'] === null || $reconciliation['inDoubt']))
            <div>
                <button type="button" class="ui-btn ui-btn-primary" wire:click="complete" @disabled(! $reconciliation['balanced'])>{{ __('banking.reconcile.complete') }}</button>
            </div>
        @endif
    </section>

    @if ($mayReconcile)
        {{-- A tick asks pickTotals() alone (renderless), and its answer is written in here; any render writes them again. --}}
        <div class="ui-panel sticky bottom-0 flex flex-wrap items-end gap-4 p-3" aria-live="polite" x-data
            x-on:reconcile-picked.window="$refs.statement.textContent = $event.detail.statement; $refs.entries.textContent = $event.detail.entries; $refs.difference.textContent = $event.detail.difference; $refs.several.hidden = ! $event.detail.several; $refs.match.disabled = $event.detail.several || (! $event.detail.agree && String($wire.part ?? '').trim() === '')">
            <dl class="m-0 grid grid-cols-[max-content_max-content] gap-x-3 gap-y-1">
                <dt class="text-muted">{{ __('banking.reconcile.picked_statement') }}</dt><dd class="m-0 text-right tabular-nums" x-ref="statement">{{ $picked['statement'] }}</dd>
                <dt class="text-muted">{{ __('banking.reconcile.picked_entries') }}</dt><dd class="m-0 text-right tabular-nums" x-ref="entries">{{ $picked['entries'] }}</dd>
                <dt class="text-muted">{{ __('banking.reconcile.picked_difference') }}</dt><dd class="m-0 text-right tabular-nums" x-ref="difference">{{ $picked['difference'] }}</dd>
            </dl>
            <x-ui::field.money name="part" :label="__('banking.reconcile.part')" :hint="__('banking.reconcile.part_hint')" modifier=".live.blur" />
            <p class="ui-note ui-note-warn m-0" x-ref="several" @if (! $picked['several']) hidden @endif>{{ __('banking.reconcile.one_line_note') }}</p>
            <button type="button" class="ui-btn ui-btn-primary" x-ref="match" wire:click="match" @disabled($picked['several'] || (! $picked['agree'] && trim($part) === ''))>{{ __('banking.reconcile.match') }}</button>
        </div>
    @endif

    <x-ui::void-dialog :asking="$asking" :message="$voidConfirm" :label="__('banking.reconcile.undo')" />
    @if ($asking === 'set_aside')
        <x-ui::confirm-dialog :message="__('banking.set_aside.confirm')" :reason="true" :max-reason="\App\Platform\Http\FieldInput::MAX_LONG_TEXT" confirm="setAside" cancel="stopAsking" :confirm-label="__('banking.set_aside.action')" />
    @elseif ($asking === 'undo_set_aside')
        <x-ui::confirm-dialog :message="__('banking.set_aside.undo_confirm')" :reason="true" :max-reason="\App\Platform\Http\FieldInput::MAX_LONG_TEXT" confirm="undoSetAside" cancel="stopAsking" :confirm-label="__('banking.set_aside.undo')" />
    @endif
</div>
