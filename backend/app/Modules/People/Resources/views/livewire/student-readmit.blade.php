{{-- Re-admit a student who left: a section of the current year and the return day. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="__('people.readmit.title_for', ['name' => $name])" :subtitle="__('people.readmit.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.students.back_to_student') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    @if (! $hasLeft)
        <p class="ui-note ui-note-warn m-0">{{ __('people.readmit.not_left') }}</p>
    @endif

    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('people.readmit.submit')">
            <x-ui::field.select name="section" :label="__('people.readmit.section')" :options="$sections" required
                :hint="$ownClass ? __('people.readmit.own_class') : null" />
            <x-ui::field.date name="returnOn" :label="__('people.readmit.return_on')" :hint="__('people.readmit.return_on_hint')" required />
        </x-ui::form>
    </div>
</div>
