{{--
    The banking reports (Livewire\Reports): with none chosen, the list; with one, its bank and day, its rows a page at a
    time in the kit's table look (the Report's own columns), and Export. Read only.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('banking.eyebrow')" :title="__($chosen?->title() ?? 'banking.reports.title')" :subtitle="$period ?? __('banking.reports.intro')">
        @if ($export !== null)
            <x-slot:actions>
                <x-ui::export-button :export="$export" />
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <nav class="flex flex-wrap gap-2" aria-label="{{ __('banking.reports.title') }}">
        @foreach ($reports as $key => $title)
            <a href="{{ route('banking.reports', ['school' => $school, 'report' => $key]) }}" @class(['ui-btn ui-btn-sm', 'ui-btn-primary' => $chosen?->key() === $key])>{{ __($title) }}</a>
        @endforeach
    </nav>

    @if ($chosen === null)
        <x-ui::empty-state :title="__('banking.reports.choose')" />
    @elseif ($banks === [])
        <x-ui::empty-state :title="__('banking.reports.no_bank')" />
    @else
        <div class="flex flex-wrap items-end gap-2">
            @if (count($banks) > 1)
                <label class="ui-label">{{ __('banking.reports.param.account') }}
                    <select class="ui-input" wire:model.live="account">
                        @foreach ($banks as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label class="ui-label">{{ __('banking.reports.param.as_of') }}
                <input type="date" class="ui-input" wire:model.live="as_of">
            </label>
        </div>

        @if ($rows === [])
            <x-ui::empty-state :title="__('banking.reports.empty')" />
        @else
            <x-ui::report-table :columns="$columns" :rows="$rows" :page="$page" />
        @endif

        <x-ui::report-pager :page="$page" :more="$more" />
    @endif
</div>
