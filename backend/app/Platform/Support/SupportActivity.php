<?php

declare(strict_types=1);

namespace App\Platform\Support;

use App\Platform\Audit\AuditVia;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Support\Models\SupportGrant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;

/**
 * What support did under each support grant of the current school (the support page): the changes it made (via =
 * support audit events of any other action) apart from the pages it opened (support.request), newest first. The
 * limit is per grant and per kind, applied in SQL (row_number over each grant), so a busy grant crowds out neither
 * another grant's events nor its own changes. Two queries, whatever the number of grants. Read under RLS.
 */
final class SupportActivity
{
    /**
     * @param  Collection<int, SupportGrant>  $grants
     * @return array<string, array{changes: list<AuditEvent>, requests: list<AuditEvent>}> grant id => its events
     */
    public function of(Collection $grants, int $perKind): array
    {
        $ids = array_values(array_map(fn (SupportGrant $grant): string => $grant->id, $grants->all()));
        $changes = $ids === [] ? [] : $this->grouped($ids, $perKind, requests: false);
        $requests = $ids === [] ? [] : $this->grouped($ids, $perKind, requests: true);

        $activity = [];
        foreach ($grants as $grant) {
            $activity[$grant->id] = ['changes' => $changes[$grant->id] ?? [], 'requests' => $requests[$grant->id] ?? []];
        }

        return $activity;
    }

    /**
     * @param  list<string>  $grantIds
     * @return array<string, list<AuditEvent>> grant id => events, newest first
     */
    private function grouped(array $grantIds, int $perKind, bool $requests): array
    {
        // Each event in the time of a grant (from its creation to its revocation or expiry, whichever came first),
        // numbered newest first within that grant.
        $ranked = AuditEvent::query()
            ->select('audit_events.*')
            ->selectRaw('support_grants.id as support_grant_id')
            ->selectRaw('row_number() over (partition by support_grants.id order by audit_events.occurred_at desc, audit_events.id desc) as support_rank')
            ->join('support_grants', function (JoinClause $join): void {
                $join->on('audit_events.occurred_at', '>=', 'support_grants.created_at')
                    ->whereRaw('audit_events.occurred_at <= least(support_grants.expires_at, coalesce(support_grants.revoked_at, support_grants.expires_at))');
            })
            ->whereIn('support_grants.id', $grantIds)
            ->where('audit_events.via', AuditVia::Support)
            ->when(
                $requests,
                fn (Builder $query) => $query->where('audit_events.action', AuditSupportRequests::ACTION),
                fn (Builder $query) => $query->where('audit_events.action', '<>', AuditSupportRequests::ACTION),
            );

        $events = AuditEvent::query()
            ->fromSub($ranked->toBase(), 'audit_events')
            ->where('support_rank', '<=', $perKind)
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->get();

        $grouped = [];
        foreach ($events as $event) {
            $grantId = $event->getAttribute('support_grant_id');
            if (is_string($grantId)) {
                $grouped[$grantId][] = $event;
            }
        }

        return $grouped;
    }
}
