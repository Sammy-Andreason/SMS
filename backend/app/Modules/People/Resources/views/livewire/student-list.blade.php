{{-- The students of one academic year: page header, the year picker, the kit table. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.eyebrow')" :title="__('people.students.title')" :subtitle="__('people.students.subtitle')">
        @if ($addUrl !== null)
            <x-slot:actions>
                <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __('people.students.add') }}</a>
            </x-slot:actions>
        @endif
    </x-ui::page-header>

    <x-ui::flash />

    <div class="flex flex-wrap items-end gap-2">
        <x-ui::field.select name="year" :label="__('people.students.year')" :options="$years" :placeholder="false" live />
        <x-ui::field.select name="enrolment" :label="__('people.students.enrolment')" :options="$enrolmentChoices" :placeholder="false" live />
    </div>

    <x-ui::table :table="$table" />
</div>
