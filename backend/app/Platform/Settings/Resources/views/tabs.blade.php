{{-- The settings screens' tabs ($tabs: tab => label and URL, from SettingsTabs; $current: the open one). --}}
<nav class="flex flex-wrap gap-1 border-b border-line" aria-label="{{ __('settings.tabs.label') }}">
    @foreach ($tabs as $tab => $link)
        <a href="{{ $link['url'] }}"
            @class(['-mb-px border-b-2 px-3 py-2 text-[13.5px] font-semibold', 'border-accent text-accent' => $current === $tab, 'border-transparent text-muted hover:text-ink' => $current !== $tab])
            @if ($current === $tab) aria-current="page" @endif>{{ $link['label'] }}</a>
    @endforeach
</nav>
