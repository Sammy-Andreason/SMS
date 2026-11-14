{{-- The settings screens' tabs ($current: school or modules), each shown to whoever may open it. --}}
@php
    $access = \App\Platform\Authorization\AccessContext::current();
    $school = app(\App\Platform\Tenancy\CurrentSchool::class)->require();
    $tabs = array_filter([
        'school' => $access?->can('settings.school.manage') ? 'settings.tabs.school' : null,
        'modules' => $access?->can('settings.modules.manage') ? 'settings.tabs.modules' : null,
    ]);
@endphp
<nav class="flex flex-wrap gap-1 border-b border-line" aria-label="{{ __('settings.tabs.label') }}">
    @foreach ($tabs as $tab => $labelKey)
        <a href="{{ route('platform.settings.'.$tab, ['school' => $school]) }}"
            @class(['-mb-px border-b-2 px-3 py-2 text-[13.5px] font-semibold', 'border-accent text-accent' => $current === $tab, 'border-transparent text-muted hover:text-ink' => $current !== $tab])
            @if ($current === $tab) aria-current="page" @endif>{{ __($labelKey) }}</a>
    @endforeach
</nav>
