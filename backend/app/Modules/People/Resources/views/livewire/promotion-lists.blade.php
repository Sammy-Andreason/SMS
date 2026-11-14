{{-- Those a promotion skips (with the reason) and those kept back (the exceptions). --}}
@if ($skipped !== [])
    <section>
        <h3 class="m-0 mb-2 text-[15px]">{{ __('people.promotion.skipped', ['count' => count($skipped)]) }}</h3>
        <div class="ui-table-wrap">
            <table class="ui-table">
                <thead><tr>
                    <th scope="col">{{ __('people.promotion.student') }}</th>
                    <th scope="col">{{ __('people.promotion.reason') }}</th>
                </tr></thead>
                <tbody>
                    @foreach ($skipped as $row)
                        <tr><td>{{ $row['name'] }}</td><td>{{ $row['reason'] }}</td></tr>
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
            @foreach ($kept as $name)
                <li>{{ $name }}</li>
            @endforeach
        </ul>
    </section>
@endif
