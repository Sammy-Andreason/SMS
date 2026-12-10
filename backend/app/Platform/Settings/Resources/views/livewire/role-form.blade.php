{{--
    A role's form: its name and description, then the ticks by group ($groups: group key => its label and options, tick => label), the
    $locked ticks checked and fixed (the school admin's), and the money warning ($pairs: each pair's line, translated).
--}}
<x-ui::form-page :eyebrow="__('settings.eyebrow')" :title="$title" :back-url="$backUrl" :back-label="__('settings.roles.back')">
    <x-slot:tabs>
        <x-ui::tabs :tabs="$tabs['tabs']" :labels="$tabs['labels']" :urls="$tabs['urls']" current="roles" :label="__('settings.tabs.label')" />
    </x-slot:tabs>
    <x-ui::form submit="save" :submit-label="__('settings.roles.save')">
        <x-ui::field.text name="name" :label="__('settings.roles.name')" required />
        <x-ui::field.textarea name="description" :label="__('settings.roles.description')" :rows="2" />

        @if ($locked !== [])
            <p class="ui-hint m-0 md:col-span-2">{{ __('settings.roles.locked_hint') }}</p>
        @endif

        @foreach ($groups as $group => $set)
            <x-ui::field.checkboxes name="permissions" :label="$set['label']" :options="$set['options']" :locked="$locked" live columns wire:key="role-group-{{ $group }}" />
        @endforeach

        @if ($pairs !== [])
            <div class="ui-note ui-note-warn m-0 flex flex-col gap-2 md:col-span-2" role="status">
                <strong>{{ __('settings.roles.money_warning_title') }}</strong>
                <ul class="m-0 flex list-disc flex-col gap-1 pl-5">
                    @foreach ($pairs as $pair)
                        <li>{{ $pair }}</li>
                    @endforeach
                </ul>
                <p class="m-0">{{ __('settings.roles.money_warning_body') }}</p>
            </div>
        @endif
    </x-ui::form>
</x-ui::form-page>
