{{-- Change a student's section from a date: the placements so far, then the new section and the day it starts. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.students.title')" :title="__('people.change_section.title_for', ['name' => $name])" :subtitle="__('people.change_section.intro')">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.change_section.back') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    @if ($enrolmentId === '')
        <p class="ui-note ui-note-warn m-0">{{ __('people.change_section.not_placed') }}</p>
    @else
        <section class="ui-panel">
            <h2 class="mt-0 mb-2 text-[16px]">{{ __('people.change_section.history') }}</h2>
            <div class="ui-table-wrap">
                <table class="ui-table">
                    <thead><tr>
                        <th scope="col">{{ __('people.students.section_col') }}</th>
                        <th scope="col">{{ __('people.change_section.from') }}</th>
                        <th scope="col">{{ __('people.change_section.until') }}</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($history as $row)
                            <tr><td>{{ $row['section'] }}</td><td>{{ $row['from'] }}</td><td>{{ $row['to'] ?? __('people.change_section.now') }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('people.change_section.submit')">
            <x-ui::field.select name="section" :label="__('people.change_section.section')" :options="$sections" required
                :hint="$sections === [] && $enrolmentId !== '' ? __('people.change_section.no_other_section') : null" />
            <x-ui::field.date name="changeOn" :label="__('people.change_section.on')" :hint="__('people.change_section.on_hint')" required />
        </x-ui::form>
    </div>
</div>
