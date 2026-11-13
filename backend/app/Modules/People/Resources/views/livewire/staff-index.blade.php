<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.staff.eyebrow')" :title="__('people.staff.title')" :subtitle="__('people.staff.subtitle')">
        @if ($addUrl !== null)
            <x-slot:actions>
                <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __('people.staff.add') }}</a>
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    @if (session('status'))
        <p class="ui-note m-0" role="status">{{ session('status') }}</p>
    @endif

    <x-ui::table :table="$table" />
</div>
