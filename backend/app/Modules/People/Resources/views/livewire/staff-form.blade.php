<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.staff.title')" :title="$title">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.staff.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>
    <div class="ui-panel">
        <p class="mt-0 mb-4 text-muted">{{ __('people.staff.form_intro') }}</p>
        <x-ui::form submit="save" :submit-label="$recordId === null ? __('people.staff.add') : __('ui.form.save')">
            <x-ui::field.text name="name" :label="__('people.staff.name')" required />
            <x-ui::field.text name="staffNo" :label="__('people.staff.staff_no')" />
            <x-ui::field.email name="email" :label="__('people.staff.email')" />
            <x-ui::field.phone name="phone" :label="__('people.staff.phone')" :hint="__('people.staff.phone_hint')" />
            <fieldset class="flex flex-col gap-2 md:col-span-2" @error('roles') aria-invalid="true" @enderror>
                <legend class="ui-label mb-1">{{ __('people.staff.roles') }}</legend>
                <div class="flex flex-wrap gap-x-5 gap-y-2">
                    @foreach ($roleOptions as $value => $label)
                        <label class="flex items-center gap-2 text-[13.5px]" wire:key="role-{{ $value }}">
                            <input type="checkbox" class="size-4 accent-accent" value="{{ $value }}" wire:model="roles">
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
                @error('roles')
                    <span class="ui-error" role="alert">{{ $message }}</span>
                @enderror
            </fieldset>
        </x-ui::form>
    </div>
</div>
