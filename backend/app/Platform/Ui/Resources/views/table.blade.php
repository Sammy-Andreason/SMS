@props(['table'])
{{--
    The kit's data table. $table is a TableView from WithDataTable::table(): search, filters and the cursor are
    the component's URL state; sorting, paging and row actions call the trait's methods, which check everything.
--}}
@php /** @var \App\Platform\Ui\Table\TableView $table */ @endphp
<div {{ $attributes->class('flex flex-col gap-3') }}>
    @if ($table->searchable || $table->filters !== [])
        <div class="flex flex-wrap items-end gap-2">
            @if ($table->searchable)
                <label class="ui-label min-w-[220px] flex-1">
                    {{ __('ui.table.search') }}
                    <input type="search" class="ui-input" wire:model.live.debounce.300ms="search" placeholder="{{ __('ui.table.search_placeholder') }}">
                </label>
            @endif
            @foreach ($table->filters as $filter)
                <label class="ui-label">
                    {{ __($filter->labelKey) }}
                    <select class="ui-input" wire:model.live="filterValues.{{ $filter->key }}">
                        <option value="{{ $filter->allValue() }}">{{ __('ui.table.all') }}</option>
                        @foreach ($filter->labels() as $value => $optionLabel)
                            <option value="{{ $value }}">{{ $optionLabel }}</option>
                        @endforeach
                    </select>
                </label>
            @endforeach
        </div>
    @endif

    @error('rowAction')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($table->rows === [])
        @if ($table->emptyTitle !== null)
            <x-ui::empty-state :title="$table->emptyTitle" />
        @else
            {{-- "Try another search or clear the filters" only where there is a search or a filter (pilot browser test, Minor 11). --}}
            <x-ui::empty-state :title="__('ui.table.empty_title')" :body="$table->searchable || $table->filters !== [] ? __('ui.table.empty_body') : null" />
        @endif
    @else
        <div class="ui-table-wrap">
            <table class="ui-table">
                <thead>
                    <tr>
                        @foreach ($table->columns as $column)
                            <th scope="col" @if ($column->isSortable()) aria-sort="{{ $table->sort === $column->key ? ($table->direction === 'asc' ? 'ascending' : 'descending') : 'none' }}" @endif>
                                @if ($column->isSortable())
                                    <button type="button" class="inline-flex items-center gap-1 font-semibold" wire:click="sortBy(@js($column->key))">
                                        {{ __($column->labelKey) }}
                                        @if ($table->sort === $column->key)
                                            <span aria-hidden="true">{{ $table->direction === 'asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </button>
                                @else
                                    {{ __($column->labelKey) }}
                                @endif
                            </th>
                        @endforeach
                        @if ($table->hasActions)
                            <th scope="col" class="text-right"><span class="sr-only">{{ __('ui.table.actions') }}</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($table->rows as $row)
                        <tr wire:key="row-{{ $row->getKey() }}" @if ($rowClass = $table->rowClass($row)) class="{{ $rowClass }}" @endif>
                            @foreach ($table->columns as $column)
                                <td @if ($column->keepsLines()) class="whitespace-pre-line" @endif>
                                    @if ($tone = $column->tone($row))
                                        <span class="ui-pill ui-pill-{{ $tone }}">{{ $column->text($row) }}</span>
                                    @elseif ($url = $column->url($row))
                                        <a href="{{ $url }}" class="font-semibold text-accent hover:underline">{{ $column->text($row) }}</a>
                                    @else
                                        {{ $column->text($row) }}
                                    @endif
                                </td>
                            @endforeach
                            @if ($table->hasActions)
                                <td class="text-right">
                                    <div class="inline-flex gap-1">
                                        @foreach ($table->actionsFor($row) as $action)
                                            <button type="button" @class(['ui-btn ui-btn-sm', 'ui-btn-danger' => $action->isDanger()])
                                                wire:click="askRowAction(@js($action->key), @js((string) $row->getKey()))">
                                                {{ __($action->labelKey) }}
                                            </button>
                                        @endforeach
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($table->previousCursor !== null || $table->nextCursor !== null)
        <nav class="flex justify-end gap-2" aria-label="{{ __('ui.table.pages') }}">
            <button type="button" class="ui-btn ui-btn-sm" @disabled($table->previousCursor === null) wire:click="goToCursor(@js($table->previousCursor))">{{ __('ui.table.previous') }}</button>
            <button type="button" class="ui-btn ui-btn-sm" @disabled($table->nextCursor === null) wire:click="goToCursor(@js($table->nextCursor))">{{ __('ui.table.next') }}</button>
        </nav>
    @endif

    @if ($table->confirming !== null && $table->confirming->confirmKey() !== null)
        <x-ui::confirm-dialog :message="__($table->confirming->confirmKey())" :warning="$table->confirmingWarning" :reason="$table->confirming->needsReason()" :reason-label="__($table->confirming->reasonKey('label'))" :reason-hint="__($table->confirming->reasonKey('hint'))" :max-reason="$table->maxReason"
            :danger="$table->confirming->isDanger()" :confirm-label="__($table->confirming->labelKey)" />
    @endif
</div>
