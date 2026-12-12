{{--
    Our People ($rows: each group in order with its people, each person's thumbnail url and whether their photo is
    stuck; $groupOptions for the person form's group; $deleting the person and $deletingGroup the group whose delete is
    being confirmed; $hasPhoto whether the person being edited has a photo; $siteUrl the About page on the site): an
    add-group line, then each group (rename, Up, Down, Add person, and Delete group when no one is in it) with its
    people (Edit, Up, Down, Delete, Try again), and the person form.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('website.eyebrow')" :title="__('website.people.title')" :subtitle="__('website.people.intro')">
        <x-slot:actions>
            <a href="{{ $siteUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.people.view_on_site') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    @if ($personOpen)
        <div class="ui-panel">
            <h2 class="m-0 mb-3 text-[15px] font-semibold">{{ $editingPersonId === null ? __('website.people.add_person') : __('website.people.edit_person') }}</h2>
            <x-ui::form submit="savePerson" :submit-label="__('website.people.save_person')">
                <x-ui::field.text name="personName" :label="__('website.people.name')" :hint="__('website.people.name_hint')" maxlength="120" />
                <x-ui::field.text name="personRole" :label="__('website.people.role')" :hint="__('website.people.role_hint')" maxlength="120" required />
                <x-ui::field.select name="personGroup" :label="__('website.people.group')" :options="$groupOptions" :placeholder="false" required />
                <x-ui::field.upload wire:model="personPhoto" :label="__('website.people.photo')" :hint="$hasPhoto ? __('website.people.photo_held') : __('website.people.photo_hint')" accept="image/jpeg,image/png,image/webp" />
                @if ($hasPhoto)
                    <x-ui::field.toggle name="removePhoto" :label="__('website.people.remove_photo')" />
                @endif
                <x-slot:secondary>
                    <button type="button" class="ui-btn" wire:click="cancelPerson">{{ __('website.people.cancel') }}</button>
                </x-slot:secondary>
            </x-ui::form>
        </div>
    @endif

    <form class="ui-panel flex flex-wrap items-end gap-3" wire:submit="addGroup" novalidate>
        <div class="min-w-[240px] flex-1">
            <label class="ui-label" for="people-group-name">{{ __('website.people.group_name') }}</label>
            <input id="people-group-name" type="text" class="ui-input" maxlength="100" wire:model="groupName" @error('groupName') aria-invalid="true" @enderror>
            @error('groupName')<span class="ui-error" role="alert">{{ $message }}</span>@enderror
            <p class="ui-hint m-0">{{ __('website.people.group_name_hint') }}</p>
        </div>
        <button type="submit" class="ui-btn ui-btn-primary">{{ __('website.people.add_group') }}</button>
    </form>

    @error('listError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($rows === [])
        <x-ui::empty-state :title="__('website.people.none')" :body="__('website.people.none_body')" />
    @endif

    @foreach ($rows as $index => ['group' => $group, 'people' => $people])
        <section class="ui-panel flex flex-col gap-3" wire:key="group-{{ $group->id }}" aria-label="{{ $group->name }}">
            <div class="flex flex-wrap items-end gap-2">
                <div class="min-w-[220px] flex-1">
                    <label class="ui-label" for="group-name-{{ $group->id }}">{{ __('website.people.group_name') }}</label>
                    <input id="group-name-{{ $group->id }}" type="text" class="ui-input" maxlength="100" wire:model="groupNames.{{ $group->id }}"
                        @error("groupNames.{$group->id}") aria-invalid="true" @enderror>
                    @error("groupNames.{$group->id}")<span class="ui-error" role="alert">{{ $message }}</span>@enderror
                </div>
                <button type="button" class="ui-btn ui-btn-sm" wire:click="renameGroup('{{ $group->id }}')">{{ __('website.people.rename') }}</button>
                @if ($index > 0)
                    <button type="button" class="ui-btn ui-btn-sm" wire:click="moveGroup('{{ $group->id }}', 'up')" aria-label="{{ __('website.people.move_up', ['name' => $group->name]) }}">{{ __('website.people.up') }}</button>
                @endif
                @if ($index < count($rows) - 1)
                    <button type="button" class="ui-btn ui-btn-sm" wire:click="moveGroup('{{ $group->id }}', 'down')" aria-label="{{ __('website.people.move_down', ['name' => $group->name]) }}">{{ __('website.people.down') }}</button>
                @endif
                <button type="button" class="ui-btn ui-btn-sm" wire:click="newPerson('{{ $group->id }}')">{{ __('website.people.add_person') }}</button>
                @if ($people === [])
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askDeleteGroup('{{ $group->id }}')" aria-label="{{ __('website.people.delete_group_label', ['name' => $group->name]) }}">{{ __('website.people.delete_group') }}</button>
                @endif
            </div>

            @if ($people === [])
                <p class="ui-hint m-0">{{ __('website.people.group_empty') }}</p>
            @else
                <ul class="m-0 flex list-none flex-col gap-2 p-0">
                    @foreach ($people as $at => ['person' => $person, 'url' => $url, 'stuck' => $stuck])
                        @php $label = $person->name ?? $person->role; @endphp
                        <li class="flex flex-wrap items-center gap-3 rounded-ui border border-line p-3" wire:key="person-{{ $person->id }}">
                            @if ($url !== null)
                                <img src="{{ $url }}" alt="{{ $label }}" class="h-14 w-14 rounded-full border border-line object-cover">
                            @endif
                            <div class="flex min-w-[200px] flex-1 flex-col">
                                <span class="font-semibold">{{ $person->name ?? __('website.people.no_name') }}</span>
                                <span class="ui-hint">{{ $person->role }}</span>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($person->name === null)
                                    <span class="ui-pill">{{ __('website.people.hidden') }}</span>
                                @endif
                                @if ($stuck)
                                    <span class="ui-pill ui-pill-warn">{{ __('website.photo_panel.not_on_site') }}</span>
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="retryPhoto('{{ $person->id }}')">{{ __('website.photo_panel.retry') }}</button>
                                @endif
                                <button type="button" class="ui-btn ui-btn-sm" wire:click="editPerson('{{ $person->id }}')">{{ __('website.people.edit') }}</button>
                                @if ($at > 0)
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="movePerson('{{ $person->id }}', 'up')" aria-label="{{ __('website.people.move_up', ['name' => $label]) }}">{{ __('website.people.up') }}</button>
                                @endif
                                @if ($at < count($people) - 1)
                                    <button type="button" class="ui-btn ui-btn-sm" wire:click="movePerson('{{ $person->id }}', 'down')" aria-label="{{ __('website.people.move_down', ['name' => $label]) }}">{{ __('website.people.down') }}</button>
                                @endif
                                <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askDeletePerson('{{ $person->id }}')">{{ __('website.people.delete') }}</button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endforeach

    @if ($deletingGroup !== null)
        <x-ui::confirm-dialog :message="__('website.people.delete_group_confirm', ['name' => $deletingGroup->name])" danger confirm="deleteGroup" cancel="cancelDeleteGroup" :confirm-label="__('website.people.delete_group')" />
    @endif

    @if ($deleting !== null)
        <x-ui::confirm-dialog :message="__('website.people.delete_confirm', ['name' => $deleting->name ?? $deleting->role])" danger confirm="deletePerson" cancel="cancelDeletePerson" :confirm-label="__('website.people.delete')" />
    @endif
</div>
