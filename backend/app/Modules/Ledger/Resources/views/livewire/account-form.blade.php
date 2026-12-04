<x-ui::form-page :eyebrow="__('ledger.books.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('ledger.accounts.back')">
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('ledger.accounts.add') : __('ui.form.save')">
        @if ($money)
            <p class="ui-note m-0 md:col-span-2">{{ __('ledger.accounts.money_hint') }}</p>
            <x-ui::field.text name="name" :label="__('ledger.accounts.name')" required />
        @else
            @if ($fixed)
                <p class="ui-note m-0 md:col-span-2">{{ __('ledger.accounts.fixed_hint') }}</p>
            @elseif ($kindFixed)
                <p class="ui-note m-0 md:col-span-2">{{ __('ledger.accounts.kind_fixed_hint') }}</p>
            @endif
            <x-ui::field.text name="code" :label="__('ledger.books.code')" :hint="__('ledger.accounts.code_hint')" maxlength="4" inputmode="numeric" :disabled="$fixed" required />
            <x-ui::field.text name="name" :label="__('ledger.accounts.name')" required />
            <x-ui::field.select name="type" :label="__('ledger.books.type')" :options="$typeOptions" :disabled="$fixed || $kindFixed" required />
            <x-ui::field.select name="parent" :label="__('ledger.accounts.parent')" :hint="__('ledger.accounts.parent_hint')" :options="$groupOptions" :placeholder="__('ledger.accounts.no_parent')" :disabled="$fixed" />
            <x-ui::field.toggle name="isPostable" :label="__('ledger.accounts.takes_entries')" :hint="__('ledger.accounts.takes_entries_hint')" :disabled="$fixed || $kindFixed" />
            <x-ui::field.select name="activity" :label="__('ledger.accounts.activity')" :hint="__('ledger.accounts.activity_hint')" :options="$activityOptions" :placeholder="__('ledger.accounts.no_activity')" />
        @endif
    </x-ui::form>
</x-ui::form-page>
