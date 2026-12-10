{{--
    The owner's school list (Schools): the kit's table screen, with the SMS cap editor above the table while the
    "SMS cap" row action has opened it for a school.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__($eyebrow)" :title="__($title)" :subtitle="__($subtitle)">
        <x-slot:actions>
            <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ __($addLabel) }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    @if ($capSchool !== null)
        <div class="ui-panel flex flex-col gap-3" wire:key="sms-cap-{{ $capSchool->id }}">
            <div>
                <h2 class="m-0 text-[15px] font-semibold">{{ __('owner.sms_cap.title') }}: {{ $capSchool->name }}</h2>
                <p class="ui-hint m-0">{{ __('owner.sms_cap.intro', ['rate' => $capRate, 'students' => $capStudents, 'cap' => $capDefault]) }}</p>
            </div>
            <x-ui::form submit="saveSmsCap" :submit-label="__('owner.sms_cap.save')">
                <x-ui::field.text name="cap" :label="__('owner.sms_cap.cap')" :hint="__('owner.sms_cap.hint')" inputmode="numeric" />
                <x-slot:secondary>
                    <button type="button" class="ui-btn" wire:click="cancelSmsCap">{{ __('owner.sms_cap.cancel') }}</button>
                </x-slot:secondary>
            </x-ui::form>
        </div>
    @endif

    @if ($domainSchool !== null)
        <div class="ui-panel flex flex-col gap-3" wire:key="website-domain-{{ $domainSchool->id }}">
            <div>
                <h2 class="m-0 text-[15px] font-semibold">{{ __('owner.website_domain.title') }}: {{ $domainSchool->name }}</h2>
                <p class="ui-hint m-0">{{ __('owner.website_domain.intro', ['slug' => $domainSchool->slug]) }}</p>
            </div>
            <x-ui::form submit="saveWebsiteDomain" :submit-label="__('owner.website_domain.save')">
                <x-ui::field.text name="domain" :label="__('owner.website_domain.domain')" :hint="__('owner.website_domain.hint')" />
                <x-slot:secondary>
                    <button type="button" class="ui-btn" wire:click="cancelWebsiteDomain">{{ __('owner.website_domain.cancel') }}</button>
                </x-slot:secondary>
            </x-ui::form>
        </div>
    @endif

    <x-ui::table :table="$table" />
</div>
