{{--
    A supplier's bill as a draft (Bills\Form): its supplier ($suppliers), their bill number (a number already on another
    bill links to it: $duplicateUrl), its dates, description and photo ($hasPhoto: one is held), and the line grid
    (account from $accounts, what it was for, amount) with its running $total ($totalUnreadable: it leaves out an amount
    that is not one, and says so). Save draft, or Submit.
--}}
<x-ui::form-page :eyebrow="__('payables.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('payables.bills.back')">
    <x-ui::form submit="save" :submit-label="__('payables.bills.save')">
        <x-ui::field.select name="supplier" :label="__('payables.bill.supplier')" :options="$suppliers" live required />
        <div class="flex flex-col gap-1">
            <x-ui::field.text name="supplierBillNo" :label="__('payables.bill.number')" :hint="__('payables.bill.number_hint')" maxlength="50" />
            @if ($duplicateUrl !== null)
                <a href="{{ $duplicateUrl }}" class="ui-hint underline">{{ __('payables.bill.duplicate_open') }}</a>
            @endif
        </div>
        <div class="flex flex-col gap-1">
            <x-ui::field.date name="billDate" :label="__('payables.bill.date')" required modifier=".live" />
            @if ($postingNotice !== null)
                <p class="ui-note ui-note-warn m-0" role="status">{{ $postingNotice }}</p>
            @endif
        </div>
        <x-ui::field.date name="dueOn" :label="__('payables.bill.due_on')" :hint="__('payables.bill.due_on_hint')" />
        <x-ui::field.text name="description" :label="__('payables.bill.description')" required full />
        <x-ui::field.upload wire:model="photo" :label="__('payables.bill.photo')" :hint="$hasPhoto ? __('payables.bill.photo_held') : __('payables.bill.photo_hint').' '.__('payables.bill.photo_needed_to_submit')" accept="image/*,application/pdf" full />

        <div class="flex flex-col gap-2 md:col-span-2">
            <div class="ui-table-wrap">
                <table class="ui-table">
                    <caption class="sr-only">{{ __('payables.bill.lines') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('payables.bill.account') }}</th>
                            <th scope="col">{{ __('payables.bill.line_description') }}</th>
                            <th scope="col" class="text-right">{{ __('payables.bill.amount') }}</th>
                            <th scope="col"><span class="sr-only">{{ __('payables.bill.remove_line') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $index => $line)
                            <tr wire:key="line-{{ $line['key'] }}">
                                <td class="min-w-[220px]">
                                    <select class="ui-input" aria-label="{{ __('payables.bill.line_account', ['line' => $index + 1]) }}" wire:model="lines.{{ $index }}.account"
                                        @error('lines.'.$index.'.account') aria-invalid="true" @enderror>
                                        <option value="">{{ __('ui.form.choose') }}</option>
                                        @foreach ($accounts as $id => $label)
                                            <option value="{{ $id }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    @error('lines.'.$index.'.account')
                                        <span class="ui-error" role="alert">{{ $message }}</span>
                                    @enderror
                                </td>
                                <td class="min-w-[200px]">
                                    <input type="text" class="ui-input" autocomplete="off" aria-label="{{ __('payables.bill.line_for', ['line' => $index + 1]) }}" wire:model="lines.{{ $index }}.description">
                                </td>
                                <td>
                                    <input type="text" class="ui-input text-right tabular-nums" inputmode="decimal" autocomplete="off"
                                        aria-label="{{ __('payables.bill.line_amount', ['line' => $index + 1]) }}" wire:model.live.blur="lines.{{ $index }}.amount"
                                        @error('lines.'.$index.'.amount') aria-invalid="true" @enderror>
                                    @error('lines.'.$index.'.amount')
                                        <span class="ui-error" role="alert">{{ $message }}</span>
                                    @enderror
                                </td>
                                <td>
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="removeLine({{ $index }})">{{ __('payables.bill.remove_line') }}</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="font-semibold">
                            <td colspan="2">{{ __('payables.bill.total') }}</td>
                            <td class="text-right tabular-nums" aria-live="polite">
                                {{ $total }}
                                @if ($totalUnreadable)
                                    <span class="ui-pill ui-pill-warn">{{ __('ui.money.totals_leave_out') }}</span>
                                @endif
                            </td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            @error('lines')
                <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
            @enderror
            <div>
                <button type="button" class="ui-btn ui-btn-sm" wire:click="addLine">{{ __('payables.bill.add_line') }}</button>
            </div>
        </div>

        <x-slot:secondary>
            <button type="button" class="ui-btn" wire:click="submit">{{ __('payables.bills.submit') }}</button>
        </x-slot:secondary>
    </x-ui::form>
</x-ui::form-page>
