{{--
    A budget (Budgets\Form). Its state, once saved (with the principal's reason when rejected). While it is a draft
    ($editable): its financial year and name, and the grid of income and expense accounts by Year and by month, each
    row's total, each column's total and the budget's; Save, and Submit to the principal. Once it is no longer a draft
    the same grid read only, and Copy to a new draft for a rejected or approved one.
--}}
<x-ui::form-page :eyebrow="__('ledger.books.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('ledger.budget.back')">
    <x-ui::flash />

    @if ($status !== null)
        <p class="m-0">
            <span @class(['ui-pill', 'ui-pill-good' => $status === 'approved', 'ui-pill-warn' => in_array($status, ['draft', 'submitted'], true)])>{{ $statusLabel }}</span>
            @if ($budget?->decision_reason !== null)
                <span class="text-muted">{{ __('ledger.budget.reason', ['reason' => $budget->decision_reason]) }}</span>
            @endif
        </p>
    @endif

    <p class="m-0 text-muted">{{ __('ledger.budget.grid_intro') }}</p>

    @if ($editable)
        <x-ui::form submit="save" :submit-label="__('ledger.budget.save')">
            <x-ui::field.select name="budgetYear" :label="__('ledger.budget.year')" :options="$years" :placeholder="false" live required />
            <x-ui::field.text name="name" :label="__('ledger.budget.name')" required />
            <div class="md:col-span-2">
                @include('ledger::livewire.budgets.grid')
            </div>
            <x-slot:secondary>
                <button type="button" class="ui-btn" wire:click="submit" wire:loading.attr="disabled">{{ __('ledger.budget.submit') }}</button>
            </x-slot:secondary>
        </x-ui::form>
    @else
        <div class="flex flex-col gap-4">
            <dl class="m-0 grid gap-2 md:grid-cols-2">
                <div><dt class="text-muted">{{ __('ledger.budget.year') }}</dt><dd class="m-0">{{ $years[$budgetYear] ?? '' }}</dd></div>
                <div><dt class="text-muted">{{ __('ledger.budget.lines_check') }}</dt><dd class="m-0 tabular-nums">{{ $budget?->total_amount->format() }}</dd></div>
            </dl>
            @include('ledger::livewire.budgets.grid')

            @error('formError')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror

            @if ($offerCopy)
                <div class="flex justify-end gap-2">
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="copy">{{ __('ledger.budget.copy') }}</button>
                </div>
            @endif
        </div>
    @endif
</x-ui::form-page>
