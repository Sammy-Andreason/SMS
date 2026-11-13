<x-school::setup.form-page tab="sections" :title="$title" :back-url="$backUrl">
    @if ($fixed === null)
        <p class="mt-0 mb-4 text-muted">{{ __('school.setup.sections.intro') }}</p>
    @endif
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('school.setup.sections.add') : __('ui.form.save')">
        @if ($fixed === null)
            <x-ui::field.select name="year" :label="__('school.setup.sections.year')" :options="$years" required />
            <x-ui::field.select name="schoolClass" :label="__('school.setup.sections.class')" :options="$classes" required />
        @else
            <div class="flex flex-col gap-1">
                <span class="ui-label">{{ __('school.setup.sections.year') }}</span>
                <span>{{ $fixed['year'] }}</span>
            </div>
            <div class="flex flex-col gap-1">
                <span class="ui-label">{{ __('school.setup.sections.class') }}</span>
                <span>{{ $fixed['class'] }}</span>
                <span class="ui-hint">{{ __('school.setup.sections.fixed_hint') }}</span>
            </div>
        @endif
        <x-ui::field.text name="name" :label="__('school.setup.sections.name')" :hint="__('school.setup.sections.name_hint')" required />
        <x-ui::field.select name="facilitator" :label="__('school.setup.sections.facilitator')" :options="$facilitators" :placeholder="__('school.setup.sections.not_assigned')" />
    </x-ui::form>
</x-school::setup.form-page>
