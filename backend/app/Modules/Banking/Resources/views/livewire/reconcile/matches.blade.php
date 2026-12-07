{{--
    What a statement line is matched to on the Reconcile screen: each match's entry (its source link when there is one),
    the amount, a stale one's note when it waits for its entry's pair to be matched (a bounced cheque's half), and for
    one who may reconcile Confirm and Not this on a proposal, Void match on any other.
--}}
@if ($row['matches'] !== [])
    <ul class="m-0 flex list-none flex-col gap-1 p-0">
        @foreach ($row['matches'] as $match)
            <li wire:key="match-{{ $match['id'] }}" class="flex flex-wrap items-center gap-2">
                @if ($match['stale'])
                    <span class="ui-pill ui-pill-warn">{{ __('banking.reconcile.stale') }}</span>
                @elseif ($match['proposed'])
                    <span class="ui-pill">{{ __('banking.reconcile.proposed') }}</span>
                @endif
                <span>{{ $match['entry'] }}</span>
                @if ($match['waiting'])
                    <span class="text-muted">{{ __('banking.reconcile.waiting_pair') }}</span>
                @endif
                <span class="tabular-nums">{{ $match['amount'] }}</span>
                @if ($match['link'] !== null)
                    <a href="{{ $match['link']['url'] }}" class="underline">{{ $match['link']['label'] }}</a>
                @endif
                @if ($mayReconcile)
                    @if ($match['proposed'] && ! $match['stale'])
                        <button type="button" class="ui-btn ui-btn-sm ui-btn-primary" wire:click="confirm(@js($match['id']))">{{ __('banking.reconcile.confirm') }}</button>
                        <button type="button" class="ui-btn ui-btn-sm" wire:click="askVoidOf(@js($match['id']))">{{ __('banking.reconcile.not_this') }}</button>
                    @else
                        <button type="button" class="ui-btn ui-btn-sm ui-btn-danger" wire:click="askVoidOf(@js($match['id']))">{{ __('banking.reconcile.undo') }}</button>
                    @endif
                @endif
            </li>
        @endforeach
    </ul>
@endif
