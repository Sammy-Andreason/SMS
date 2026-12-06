@props([
    'page',
    'more',
])
{{--
    A report's pages (Platform\Ui\Table\WithPages): Previous after the first page, the page number, Next while
    there are more rows; nothing on a report of one page.
--}}
@if ($page > 1 || $more)
    <nav class="flex items-center gap-2" aria-label="{{ __('ui.report.pages') }}">
        @if ($page > 1)
            <button type="button" class="ui-btn" wire:click="previousPage">{{ __('ui.report.previous') }}</button>
        @endif
        <span class="text-muted">{{ __('ui.report.page', ['page' => $page]) }}</span>
        @if ($more)
            <button type="button" class="ui-btn" wire:click="nextPage">{{ __('ui.report.next') }}</button>
        @endif
    </nav>
@endif
