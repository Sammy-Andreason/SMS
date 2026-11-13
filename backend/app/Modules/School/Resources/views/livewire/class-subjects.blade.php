<x-school::setup.form-page tab="classes" :title="$title" :back-url="$backUrl">
    @if ($options === [])
        <x-ui::empty-state :title="__('school.setup.class_subjects.none_title')" :body="__('school.setup.class_subjects.none_body')" />
    @else
        <x-ui::form submit="save" :submit-label="__('school.setup.class_subjects.save')">
            <fieldset class="flex flex-col gap-2 md:col-span-2">
                <legend class="ui-label mb-1">{{ __('school.setup.class_subjects.label') }}</legend>
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($options as $id => $name)
                        <label class="flex items-center gap-2 text-[13.5px]" wire:key="subject-{{ $id }}">
                            <input type="checkbox" class="size-4 accent-accent" value="{{ $id }}" wire:model="subjects">
                            {{ $name }}
                        </label>
                    @endforeach
                </div>
                <span class="ui-hint">{{ __('school.setup.class_subjects.hint') }}</span>
                @error('subjects')
                    <span class="ui-error" role="alert">{{ $message }}</span>
                @enderror
            </fieldset>
        </x-ui::form>
    @endif
</x-school::setup.form-page>
