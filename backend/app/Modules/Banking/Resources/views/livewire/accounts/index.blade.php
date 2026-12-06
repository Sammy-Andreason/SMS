{{-- The school's banks (Accounts\Index): $table, and $addBankUrl (the chart of accounts, where a bank is added) for whoever may open it. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('banking.eyebrow')" :title="__('banking.accounts.title')" :subtitle="__('banking.accounts.intro')">
        @if ($addBankUrl !== null)
            <x-slot:actions>
                <a href="{{ $addBankUrl }}" class="ui-btn">{{ __('banking.accounts.add_bank') }}</a>
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <x-ui::flash />

    <x-ui::table :table="$table" />
</div>
