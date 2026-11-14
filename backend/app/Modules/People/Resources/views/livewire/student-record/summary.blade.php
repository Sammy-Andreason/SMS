{{-- The record as read-only rows, by section ($summary: section => list of label and value). --}}
@foreach ($summary as $section => $rows)
    @if ($rows !== [])
        <section>
            <h3 class="m-0 mb-2 text-[15px]">{{ $sectionLabels[$section] }}</h3>
            <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
                @foreach ($rows as $row)
                    <dt class="text-muted">{{ $row['label'] }}</dt>
                    <dd class="m-0 break-words">{{ $row['value'] }}</dd>
                @endforeach
            </dl>
        </section>
    @endif
@endforeach
