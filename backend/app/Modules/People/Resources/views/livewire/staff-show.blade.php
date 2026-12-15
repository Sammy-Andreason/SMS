{{-- A staff member's record to read: Details and Qualifications (P2); the CID as the viewer may see it. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.staff.title')" :title="$staff->name">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.staff.back') }}</a>
            @if ($editUrl !== null)
                <a href="{{ $editUrl }}" class="ui-btn ui-btn-primary">{{ __('people.staff.edit_button') }}</a>
            @endif
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    @if ($staff->archived_at !== null)
        <div class="flex flex-wrap gap-2">
            <span class="ui-pill ui-pill-mute">{{ __('people.staff.archived') }}</span>
        </div>
    @endif

    <div class="ui-panel flex flex-col gap-4">
        <section>
            <h3 class="m-0 mb-2 text-[15px]">{{ __('people.staff.details') }}</h3>
            @if ($details === [])
                <p class="m-0 text-muted">{{ __('people.staff.nothing_recorded') }}</p>
            @else
                <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
                    @foreach ($details as $row)
                        <dt class="text-muted">{{ $row['label'] }}</dt>
                        <dd class="m-0 break-words">{{ $row['value'] }}</dd>
                    @endforeach
                </dl>
            @endif
        </section>

        <section class="border-t border-line pt-4">
            <h3 class="m-0 mb-2 text-[15px]">{{ __('people.staff.qualifications') }}</h3>
            @if ($staff->qualifications === null)
                <p class="m-0 text-muted">{{ __('people.staff.nothing_recorded') }}</p>
            @else
                <p class="m-0 break-words whitespace-pre-line">{{ $staff->qualifications }}</p>
            @endif
        </section>
    </div>
</div>
