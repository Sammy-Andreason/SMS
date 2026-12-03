{{-- Enrol an existing student in a year: the year, a section of it (any class), and the joining day. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="__('people.enrol.title_for', ['name' => $name])" :subtitle="__('people.enrol.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.students.back_to_student') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    @if ($hasLeft)
        <p class="ui-note ui-note-warn m-0">{{ __('people.enrol.has_left') }}</p>
    @endif

    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('people.enrol.submit')">
            <x-ui::field.select name="year" :label="__('people.enrol.year')" :options="$years" :placeholder="false" live required />
            <x-ui::field.select name="section" :label="__('people.enrol.section')" :options="$sections" required
                :hint="$sections === [] ? __('people.enrol.no_sections') : null" />
            <x-ui::field.date name="joinedOn" :label="__('people.enrol.joined_on')" :hint="__('people.enrol.joined_on_hint')" required />
        </x-ui::form>
    </div>
</div>
