@foreach ($emergencyContacts as $i => $contact)
    <h3 class="m-0 text-[15px] md:col-span-2" wire:key="emergency-{{ $i }}">{{ __('people.students.emergency.contact', ['n' => $i + 1]) }}</h3>
    <x-ui::field.text name="emergencyContacts.{{ $i }}.name" :label="__('people.students.emergency.name')" />
    <x-ui::field.text name="emergencyContacts.{{ $i }}.relationship" :label="__('people.students.emergency.relationship')" />
    <x-ui::field.phone name="emergencyContacts.{{ $i }}.phone" :label="__('people.students.emergency.phone')" />
@endforeach
@error('emergencyContacts')
    <p class="ui-note ui-note-bad m-0 md:col-span-2" role="alert">{{ $message }}</p>
@enderror
@if (count($emergencyContacts) < $maxContacts)
    <div class="md:col-span-2">
        <button type="button" class="ui-btn ui-btn-sm" wire:click="addEmergencyContact">{{ __('people.students.emergency.add') }}</button>
    </div>
@endif
