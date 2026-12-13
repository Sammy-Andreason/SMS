@props(['current'])
{{-- The School setup tabs, after the prototype: academic years, classes, sections, subjects; and the calendar for those who manage it. --}}
@php($tabs = ['years' => 'school.setup.tabs.years', 'classes' => 'school.setup.tabs.classes', 'sections' => 'school.setup.tabs.sections', 'subjects' => 'school.setup.tabs.subjects'])
@can('school.calendar.manage')
    @php($tabs['calendar'] = 'school.setup.tabs.calendar')
@endcan
<nav class="flex flex-wrap gap-1 border-b border-line" aria-label="{{ __('school.setup.tabs.label') }}">
    @foreach ($tabs as $tab => $labelKey)
        <a href="{{ route('school.setup.'.$tab, ['school' => app(\App\Platform\Tenancy\CurrentSchool::class)->require()]) }}"
            @class(['-mb-px border-b-2 px-3 py-2 text-[13.5px] font-semibold', 'border-accent text-accent' => $current === $tab, 'border-transparent text-muted hover:text-ink' => $current !== $tab])
            @if ($current === $tab) aria-current="page" @endif>{{ __($labelKey) }}</a>
    @endforeach
</nav>
