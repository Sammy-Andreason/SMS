{{-- Parents with no email: each with their mobile and their current children, each child linked to the Parents tab of their record. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.guardians_no_email.eyebrow')" :title="__('people.guardians_no_email.title')" :subtitle="__('people.guardians_no_email.subtitle')" />

    @if ($rows === [] && $page === 1)
        <x-ui::empty-state :title="__('people.guardians_no_email.empty')" />
    @else
        <div class="overflow-x-auto">
            <table class="ui-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('people.guardians_no_email.parent') }}</th>
                        <th scope="col">{{ __('people.guardians_no_email.phone') }}</th>
                        <th scope="col">{{ __('people.guardians_no_email.children') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="guardian-{{ $row['id'] }}">
                            <td>{{ $row['name'] }}</td>
                            <td>{{ $row['phone'] }}</td>
                            <td>
                                @foreach ($row['children'] as $child)
                                    <a href="{{ $child['url'] }}" class="font-semibold text-accent hover:underline">{{ $child['name'] }}</a>@if (! $loop->last), @endif
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <x-ui::report-pager :page="$page" :more="$more" />
    @endif
</div>
