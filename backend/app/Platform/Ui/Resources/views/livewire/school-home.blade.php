<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('ui.home.eyebrow')" :title="$school->name" :subtitle="__('ui.home.subtitle')" />
    <x-ui::empty-state :title="__('ui.home.empty_title')" :body="__('ui.home.empty_body')" />
</div>
