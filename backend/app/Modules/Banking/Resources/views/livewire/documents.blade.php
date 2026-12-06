{{--
    A Banking list (Transfers\Index, Adjustments\Index): $title and $subtitle, New ($addUrl with $addLabel, for whoever
    records) and the other list ($otherUrl, $otherLabel); one document only ($one, with $allUrl back to all); the rows in
    the kit's report table ($columns, $rows, a voided one struck through) with Void on the rows that may be voided now
    ($rowActions), the pages ($more), and the Void dialog ($voidConfirm, $voidLabel). $empty when there is nothing.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('banking.eyebrow')" :title="$title" :subtitle="$subtitle">
        <x-slot:actions>
            <a href="{{ $otherUrl }}" class="ui-btn">{{ $otherLabel }}</a>
            @if ($addUrl !== null)
                <a href="{{ $addUrl }}" class="ui-btn ui-btn-primary">{{ $addLabel }}</a>
            @endif
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($one)
        <p class="ui-note m-0">{{ __('banking.one_shown') }} <a href="{{ $allUrl }}" class="underline">{{ __('banking.show_all') }}</a></p>
    @endif

    @if ($rows === [])
        <x-ui::empty-state :title="$empty" />
    @else
        <x-ui::report-table :columns="$columns" :rows="$rows" :page="$page" :actions="$rowActions" />
    @endif

    <x-ui::report-pager :page="$page" :more="$more" />

    <x-ui::void-dialog :asking="$asking" :message="$voidConfirm" :label="$voidLabel" />
</div>
