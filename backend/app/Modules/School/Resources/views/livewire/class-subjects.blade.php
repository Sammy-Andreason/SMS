<x-school::setup.form-page tab="classes" :title="$title" :back-url="$backUrl">
    @if ($options === [])
        <x-ui::empty-state :title="__('school.setup.class_subjects.none_title')" :body="__('school.setup.class_subjects.none_body')" />
    @else
        <x-ui::form submit="save" :submit-label="__('school.setup.class_subjects.save')">
            <x-ui::field.checkboxes name="subjects" :label="__('school.setup.class_subjects.label')" :options="$options" :hint="__('school.setup.class_subjects.hint')" columns />
        </x-ui::form>
    @endif
</x-school::setup.form-page>
