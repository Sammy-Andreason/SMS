{{-- Full-page layout for the school web's screens (Livewire #[Layout('ui::layouts.school')]). --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('ui::layouts.head')
</head>
{{-- A file a screen opens in a new tab (OpensFiles::openFileInTab); in this tab when the browser blocks a new one. --}}
<body class="min-h-screen" x-data x-on:ui-open-tab.window="const tab = window.open($event.detail.url, '_blank'); if (tab) { tab.opener = null } else { window.location.href = $event.detail.url }">
    {{-- A document the last save made, opened once in a new tab (NextPageDocument); nothing more when the browser blocks it: the flash links it. --}}
    @php($nextDocument = \App\Platform\Ui\NextPageDocument::current())
    @if ($nextDocument !== null && $nextDocument['open'] !== null)
        <div hidden data-open="{{ $nextDocument['open'] }}" x-init="const tab = window.open($el.dataset.open, '_blank'); if (tab) { tab.opener = null }"></div>
    @endif
    <x-ui::shell :shell="app(\App\Platform\Ui\Shell::class)->current()">
        {{ $slot }}
    </x-ui::shell>
</body>
</html>
