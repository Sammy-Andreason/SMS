{{-- One statement line's own text on the Reconcile screen: the day, what it says, its reference, money in or out. --}}
<span class="inline-flex w-full flex-wrap items-baseline justify-between gap-x-3">
    <span>
        <span class="tabular-nums">{{ $row['date'] }}</span>
        <span>{{ $row['description'] }}</span>
        @if ($row['reference'] !== '')
            <span class="text-muted">{{ $row['reference'] }}</span>
        @endif
    </span>
    <span class="tabular-nums">
        @if ($row['in'] !== '')
            {{ __('banking.reconcile.in', ['amount' => $row['in']]) }}
        @else
            {{ __('banking.reconcile.out', ['amount' => $row['out']]) }}
        @endif
    </span>
</span>
