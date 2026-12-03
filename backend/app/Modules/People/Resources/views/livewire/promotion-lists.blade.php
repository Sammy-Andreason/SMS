{{-- Those a promotion skips (with the reason) and those kept back (the exceptions); after the run, each left without a place links to Enrol in a year. --}}
@if ($skipped !== [])
    @php($links = array_filter(array_column($skipped, 'enrolUrl')) !== [])
    <section>
        <h3 class="m-0 mb-2 text-[15px]">{{ __('people.promotion.skipped', ['count' => count($skipped)]) }}</h3>
        <div class="ui-table-wrap">
            <table class="ui-table">
                <thead><tr>
                    <th scope="col">{{ __('people.promotion.student') }}</th>
                    <th scope="col">{{ __('people.promotion.reason') }}</th>
                    @if ($links)
                        <th scope="col"><span class="sr-only">{{ __('people.promotion.enrol_link') }}</span></th>
                    @endif
                </tr></thead>
                <tbody>
                    @foreach ($skipped as $row)
                        <tr>
                            <td>{{ $row['name'] }}</td>
                            <td>{{ $row['reason'] }}</td>
                            @if ($links)
                                <td>
                                    @if ($row['enrolUrl'] !== null)
                                        <a href="{{ $row['enrolUrl'] }}" class="ui-btn">{{ __('people.promotion.enrol_link') }}</a>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
@if ($kept !== [])
    <section>
        <h3 class="m-0 mb-2 text-[15px]">{{ __('people.promotion.kept', ['count' => count($kept)]) }}</h3>
        <ul class="m-0 pl-5">
            @foreach ($kept as $row)
                <li>
                    {{ $row['name'] }}
                    @if ($row['enrolUrl'] !== null)
                        <a href="{{ $row['enrolUrl'] }}" class="ui-btn ml-2">{{ __('people.promotion.enrol_link') }}</a>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
@endif
