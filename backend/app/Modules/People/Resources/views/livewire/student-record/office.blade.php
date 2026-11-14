@if (! $editing)
    @if ($sections === [])
        <p class="ui-note ui-note-warn m-0 md:col-span-2">{{ __('people.students.no_sections') }}</p>
    @endif
    <x-ui::field.select name="section" :label="__('people.students.field.section')" :options="$sections" required live />
    <x-ui::field.date name="joinedOn" :label="__('people.students.field.joined_on')" :hint="__('people.students.joined_on_hint')" required />
@endif
<x-ui::field.date name="details.applicationDate" :label="__('people.students.field.application_date')" />
<x-ui::field.text name="details.applicationNo" :label="__('people.students.field.application_no')" />
@php($remarks = \App\Platform\Ui\FieldId::of('details.officeRemarks', null, $errors))
<x-ui::field.frame name="details.officeRemarks" :label="__('people.students.field.office_remarks')" :field="$remarks" full>
    <textarea id="{{ $remarks->id }}" class="ui-input resize-y" rows="3" wire:model="details.officeRemarks"
        @if ($remarks->invalid) aria-invalid="true" @endif
        @if ($remarks->describedBy !== null) aria-describedby="{{ $remarks->describedBy }}" @endif></textarea>
</x-ui::field.frame>
