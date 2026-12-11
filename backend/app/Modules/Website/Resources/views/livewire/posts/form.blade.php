{{--
    A News & Updates post ($heading, the page heading; $kinds, $hasCover, $siteUrl the post on the site once published, $previewUrl its
    staff preview once saved, $backUrl). A vacancy's job type and apply-by date show only for a vacancy.
--}}
<x-ui::form-page :eyebrow="__('website.eyebrow')" :title="$heading" :back-url="$backUrl" :back-label="__('website.posts.back')">
    @if ($siteUrl !== null || $previewUrl !== null)
        <div class="mb-4 flex flex-wrap gap-2">
            @if ($siteUrl !== null)
                <a href="{{ $siteUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.posts.view_on_site') }}</a>
            @endif
            @if ($previewUrl !== null)
                <a href="{{ $previewUrl }}" class="ui-btn" target="_blank" rel="noopener">{{ __('website.posts.preview') }}</a>
            @endif
        </div>
    @endif
    <x-ui::form submit="save" :submit-label="$recordId === null ? __('website.posts.add') : __('ui.form.save')">
        <x-ui::field.select name="kind" :label="__('website.posts.kind')" :options="$kinds" :placeholder="false" live required />
        <x-ui::field.date name="shownOn" :label="__('website.posts.shown_on')" :hint="__('website.posts.shown_on_hint')" required />
        <x-ui::field.text name="title" :label="__('website.posts.title')" maxlength="150" required full />
        @if ($kind === 'vacancy')
            <x-ui::field.text name="jobType" :label="__('website.posts.job_type')" :hint="__('website.posts.job_type_hint')" maxlength="100" />
            <x-ui::field.date name="applyBy" :label="__('website.posts.apply_by')" />
        @endif
        <x-ui::field.textarea name="summary" :label="__('website.posts.summary')" :hint="__('website.posts.summary_hint')" maxlength="300" rows="2" />
        <x-ui::field.textarea name="body" :label="__('website.posts.body')" :hint="__('website.text.hint')" rows="12" />
        <x-ui::field.upload wire:model="cover" :label="__('website.posts.cover')" :hint="$hasCover ? __('website.posts.cover_held') : __('website.posts.cover_hint')" accept="image/jpeg,image/png,image/webp" />
        <x-ui::field.text name="coverAlt" :label="__('website.posts.cover_alt')" :hint="__('website.posts.cover_alt_hint')" maxlength="255" />
        @if ($hasCover)
            <x-ui::field.toggle name="removeCover" :label="__('website.posts.remove_cover')" />
        @endif
    </x-ui::form>
</x-ui::form-page>
