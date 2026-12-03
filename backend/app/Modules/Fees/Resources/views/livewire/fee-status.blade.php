{{--
    Fee status (Livewire\FeeStatus): the year, status and plan filters, where the drill-down stands (school, class,
    section) with a way back up, and the level's table: a row per class, section or student, then the total. A class or
    section row opens the next level; a student row links to their fees page. The advance column is what the books
    hold, with what the students may still use beside it when a refund asked for holds part of it. The figures are the
    year's: for the whole school, the reconciliation to the books under the total (review I4). Read only.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.status.eyebrow')" :title="__('fees.status.title')" :subtitle="__('fees.status.intro')">
        @if ($export !== null)
            <x-slot:actions>
                <x-ui::export-button :export="$export" />
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <div class="flex flex-wrap items-end gap-2">
        <label class="ui-label">
            {{ __('fees.status.year') }}
            <select class="ui-input" wire:model.live="year">
                @foreach ($years as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="ui-label">
            {{ __('fees.status.status') }}
            <select class="ui-input" wire:model.live="status">
                <option value="">{{ __('fees.status.any') }}</option>
                @foreach ($statuses as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="ui-label">
            {{ __('fees.setup.plan') }}
            <select class="ui-input" wire:model.live="plan">
                <option value="">{{ __('fees.status.any') }}</option>
                @foreach ($plans as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
    </div>

    @if ($table === null)
        <x-ui::empty-state :title="__('fees.status.no_year')" />
    @else
        <nav class="flex flex-wrap items-center gap-2" aria-label="{{ __('fees.status.where') }}">
            <span class="ui-pill ui-pill-mute">{{ $table->level->label() }}</span>
            <span class="text-muted">{{ __('fees.status.for_year', ['year' => $yearName]) }}</span>
            @if ($className !== null)
                <span>{{ $className }}</span>
            @endif
            @if ($sectionName !== null)
                <span>· {{ $sectionName }}</span>
            @endif
            @if ($table->level !== \App\Modules\Fees\FeeStatusLevel::School)
                <button type="button" class="ui-btn" wire:click="up">{{ __('fees.status.up') }}</button>
            @endif
        </nav>

        @if ($table->rows === [])
            <x-ui::empty-state :title="__('fees.status.empty')" />
        @else
            <div class="overflow-x-auto">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ $table->level->nameColumn() }}</th>
                            <th scope="col" class="text-right">{{ __('fees.status.column.students') }}</th>
                            @foreach ($columns as $column)
                                <th scope="col" class="text-right">{{ __($column->labelKey) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ([...$table->rows, $table->total] as $row)
                            <tr wire:key="fee-status-{{ $row->id === '' ? 'total' : $row->id }}" @class(['font-semibold' => $row->id === ''])>
                                <td>
                                    @if ($row->id === '')
                                        {{ $row->label }}
                                    @elseif ($table->level === \App\Modules\Fees\FeeStatusLevel::Section)
                                        <a href="{{ route('fees.students.show', ['school' => $school, 'student' => $row->id]) }}">{{ $row->label }}</a>
                                    @else
                                        <button type="button" class="ui-btn ui-btn-ghost ui-btn-sm" wire:click="drill('{{ $row->id }}')">{{ $row->label }}</button>
                                    @endif
                                </td>
                                <td class="text-right tabular-nums">{{ $row->students }}</td>
                                @foreach ($columns as $column)
                                    @php($figure = $row->figures()[$column->key])
                                    <td @class(['text-right tabular-nums', 'text-bad' => $column->key === 'overdue' && $figure->isPositive()])>
                                        {{ $figure->format() }}
                                        @if ($column->key === 'advance' && ! $row->usableAdvance->equals($row->advance))
                                            <span class="block text-muted text-[13px]">{{ __('fees.status.usable', ['amount' => $row->usableAdvance->format()]) }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($table->reconciliation !== null)
            @php($r = $table->reconciliation)
            <section class="ui-panel" aria-labelledby="fee-status-reconcile">
                <h2 id="fee-status-reconcile" class="m-0 text-[18px]">{{ __('fees.status.reconcile.title') }}</h2>
                <table class="ui-table mt-2">
                    <thead><tr><th scope="col"></th><th scope="col" class="text-right">{{ __('fees.status.column.outstanding') }}</th><th scope="col" class="text-right">{{ __('fees.status.column.advance') }}</th></tr></thead>
                    <tbody>
                        <tr><td>{{ __('fees.status.for_year', ['year' => $yearName]) }}</td><td class="text-right tabular-nums">{{ $r->yearOutstanding->format() }}</td><td class="text-right tabular-nums">{{ $r->yearAdvance->format() }}</td></tr>
                        <tr><td>{{ __('fees.status.reconcile.others') }}</td><td class="text-right tabular-nums">{{ $r->otherOutstanding->format() }}</td><td class="text-right tabular-nums">{{ $r->otherAdvance->format() }}</td></tr>
                        <tr class="font-semibold"><td>{{ __('fees.status.reconcile.books') }}</td><td class="text-right tabular-nums">{{ $r->booksReceivable->format() }}</td><td class="text-right tabular-nums">{{ $r->booksAdvance->format() }}</td></tr>
                    </tbody>
                </table>
                @if (! $r->ties)
                    <p class="ui-note ui-note-bad m-0 mt-2" role="alert">{{ __('fees.status.reconcile.differs') }}</p>
                @endif
            </section>
        @endif
    @endif
</div>
