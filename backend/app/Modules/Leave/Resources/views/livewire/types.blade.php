{{-- The leave types (Types\Index): the leave year's start month with its own save, then the types' table ($table, $addUrl, $months). --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('leave.eyebrow')" :title="__('leave.types.title')" :subtitle="__('leave.types.intro')" />
    <x-ui::flash />

    <div class="ui-panel">
        <x-ui::form submit="saveYearStart" :submit-label="__('leave.year_start.save')">
            <x-ui::field.select name="yearStartMonth" :label="__('leave.year_start.label')" :hint="__('leave.year_start.hint')"
                :options="$months" :placeholder="false" required />
        </x-ui::form>
    </div>

    @if ($addUrl !== null)
        <div class="flex flex-wrap items-end gap-2">
            <span class="flex-1"></span>
            <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __('leave.types.add') }}</a>
        </div>
    @endif

    <x-ui::table :table="$table" />
</div>
