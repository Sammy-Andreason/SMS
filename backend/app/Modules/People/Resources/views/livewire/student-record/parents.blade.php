@if ($editing)
    {{-- A guardian is one person for all their children here: a change on this tab reaches each of them. --}}
    <p class="ui-note m-0 md:col-span-2">{{ __('people.students.parents_shared_hint') }}</p>
@endif
@foreach ($slotLabels as $slotKey => $slotLabel)
    <div class="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3 md:col-span-2">
        <h3 class="m-0 text-[15px]">{{ $slotLabel }}</h3>
        @if (in_array($slotKey, $removable, true))
            {{-- Task 22: a parent is taken off with a reason, never by blanking the slot. --}}
            <button type="button" class="ui-btn" wire:click="askRemove('{{ $slotKey }}')">{{ __('people.students.remove_parent') }}</button>
        @endif
    </div>
    <x-ui::field.text name="guardians.{{ $slotKey }}.name" :label="__('people.students.guardian.name')" />
    <x-ui::field.text name="guardians.{{ $slotKey }}.cid" :label="__('people.students.guardian.cid')" />
    <x-ui::field.text name="guardians.{{ $slotKey }}.occupation" :label="__('people.students.guardian.occupation')" />
    <x-ui::field.text name="guardians.{{ $slotKey }}.workAddress" :label="__('people.students.guardian.work_address')" />
    <x-ui::field.phone name="guardians.{{ $slotKey }}.phone" :label="__('people.students.guardian.phone')" />
    {{-- Required for every parent given (SaveGuardian); not the browser's required, which would block an empty slot. --}}
    <x-ui::field.email name="guardians.{{ $slotKey }}.email" :label="__('people.students.guardian.email')" :hint="__('people.students.guardian.email_hint')" />
    @if ($slotKey === 'guardian')
        <x-ui::field.text name="guardians.guardian.relationship" :label="__('people.students.guardian.relationship')" />
    @endif
@endforeach
@if ($unslotted !== [])
    {{-- Parents linked before Father, Mother and Guardian existed: listed so they can be removed too. --}}
    <div class="mt-2 flex flex-col gap-2 border-t border-line pt-3 md:col-span-2">
        <h3 class="m-0 text-[15px]">{{ __('people.students.unslotted_parents') }}</h3>
        @foreach ($unslotted as $parent)
            <div class="flex flex-wrap items-center justify-between gap-2" wire:key="unslotted-{{ $parent['id'] }}">
                <span>{{ $parent['name'] }}</span>
                <button type="button" class="ui-btn" wire:click="askRemoveUnslotted('{{ $parent['id'] }}')">{{ __('people.students.remove_parent') }}</button>
            </div>
        @endforeach
    </div>
@endif
<div class="border-t border-line pt-3 md:col-span-2">
    <x-ui::field.select name="primaryGuardian" :label="__('people.students.guardian.primary')" :options="$slotLabels" :hint="__('people.students.primary_hint')" :placeholder="__('people.students.primary_first')" />
</div>
@error('guardians')
    <p class="ui-note ui-note-bad m-0 md:col-span-2" role="alert">{{ $message }}</p>
@enderror
