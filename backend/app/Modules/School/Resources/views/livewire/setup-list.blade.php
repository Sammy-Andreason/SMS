{{--
    A School setup list: the page header, the setup tabs, an optional year picker (sections), and the kit table.
    $tab, $table (TableView), $addUrl (null when the user may not add), $addLabel, and optionally $years/$year.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('school.setup.eyebrow')" :title="__('school.setup.title')" :subtitle="__('school.setup.subtitle')" />
    <x-school::setup.tabs :current="$tab" />

    @if (session('status'))
        <p class="ui-note m-0" role="status">{{ session('status') }}</p>
    @endif

    <div class="flex flex-wrap items-end gap-2">
        @isset($years)
            <label class="ui-label">
                {{ __('school.setup.sections.year') }}
                <select class="ui-input" wire:model.live="year">
                    @foreach ($years as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        @endisset
        <span class="flex-1"></span>
        @if ($addUrl !== null)
            <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __($addLabel) }}</a>
        @endif
    </div>

    <x-ui::table :table="$table" />
</div>
