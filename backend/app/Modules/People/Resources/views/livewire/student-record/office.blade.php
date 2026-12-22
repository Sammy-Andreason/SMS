@if (! $editing)
    @if ($sections === [])
        <p class="ui-note ui-note-warn m-0 md:col-span-2">{{ __('people.students.no_sections') }}</p>
    @endif
    <x-ui::field.select name="section" :label="__('people.students.field.section')" :options="$sections" required live />
    <x-ui::field.date name="joinedOn" :label="__('people.students.field.joined_on')" :hint="__('people.students.joined_on_hint')" required />
    @if (($joinedOnMoved ?? null) !== null)
        <p class="ui-note ui-note-warn m-0 md:col-span-2" role="status">{{ $joinedOnMoved }}</p>
    @endif
@elseif (($joinedOnEditable ?? false) === true)
    <x-ui::field.date name="joinedOn" :label="__('people.students.field.joined_on')" :hint="__('people.students.joined_on_edit_hint')" required />
@endif
<x-ui::field.date name="details.applicationDate" :label="__('people.students.field.application_date')" />
<x-ui::field.text name="details.applicationNo" :label="__('people.students.field.application_no')" />
<x-ui::field.textarea name="details.officeRemarks" :label="__('people.students.field.office_remarks')" class="resize-y" />
