{{-- Messages ($table, $notEmailed: how many not yet handled were not emailed, spam not counted): the kit's list. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('website.eyebrow')" :title="__('website.messages.title_list')" :subtitle="__('website.messages.intro')" />

    <x-ui::flash />

    @if ($notEmailed === 1)
        <p class="ui-note ui-note-warn m-0" role="status">{{ __('website.messages.not_emailed_one') }}</p>
    @elseif ($notEmailed > 1)
        <p class="ui-note ui-note-warn m-0" role="status">{{ __('website.messages.not_emailed_many', ['count' => $notEmailed]) }}</p>
    @endif

    <x-ui::table :table="$table" />
</div>
