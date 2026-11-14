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
 * another grant's events nor its own changes. A fixed number of queries, whatever the number of grants. Read under
 * RLS.
 */
final class SupportActivity
{
    /**
     * @param  Collection<int, SupportGrant>  $grants
     * @return array<string, array{changes: list<AuditEvent>, requests: list<AuditEvent>}> grant id => its events
     */
    public function of(Collection $grants, int $perKind): array
    {
        if ($grants->isEmpty()) {
            return [];
        }

        $ids = self::ids($grants);
        $changes = $this->grouped($ids, $perKind, requests: false);
        $requests = $this->grouped($ids, $perKind, requests: true);

        $activity = [];
        foreach ($grants as $grant) {
            $activity[$grant->id] = ['changes' => $changes[$grant->id] ?? [], 'requests' => $requests[$grant->id] ?? []];
        }

        return $activity;
    }

    /**
     * How many changes and pages opened each grant has, in one query.
     *
     * @param  Collection<int, SupportGrant>  $grants
     * @return array<string, array{changes: int, requests: int}> grant id => counts
     */
    public function counts(Collection $grants): array
    {
        $counts = [];
        foreach ($grants as $grant) {
            $counts[$grant->id] = ['changes' => 0, 'requests' => 0];
        }

        if ($grants->isEmpty()) {
            return $counts;
        }

        $rows = $this->inGrants(self::ids($grants))
            ->toBase()
            ->select('support_grants.id as support_grant_id')
            ->selectRaw('count(*) filter (where audit_events.action = ?) as requests', [AuditSupportRequests::ACTION])
            ->selectRaw('count(*) filter (where audit_events.action <> ?) as changes', [AuditSupportRequests::ACTION])
            ->groupBy('support_grants.id')
            ->get();

        foreach ($rows as $row) {
            $grantId = is_string($row->support_grant_id ?? null) ? $row->support_grant_id : null;
            if ($grantId !== null && isset($counts[$grantId])) {
                $counts[$grantId] = ['changes' => self::int($row->changes ?? 0), 'requests' => self::int($row->requests ?? 0)];
            }
        }

        return $counts;
    }

    /** What the support page prints for an event: a change's action, or the page a request opened. */
    public static function label(AuditEvent $event): string
    {
        if ($event->action !== AuditSupportRequests::ACTION) {
            return $event->action;
        }

        $page = $event->after['page'] ?? $event->after['path'] ?? null;

        return is_string($page) ? $page : '';
    }

    /**
     * @param  list<string>  $grantIds
     * @return array<string, list<AuditEvent>> grant id => events, newest first
     */
    private function grouped(array $grantIds, int $perKind, bool $requests): array
    {
        // Numbered newest first within each grant, so the limit is per grant (and, by the action filter, per kind).
        $ranked = $this->inGrants($grantIds)
            // Only what the page prints, the key, and the school the outer query's scope filters on.
            ->select(['audit_events.id', 'audit_events.school_id', 'audit_events.occurred_at', 'audit_events.action', 'audit_events.after'])
            ->selectRaw('support_grants.id as support_grant_id')
            ->selectRaw('row_number() over (partition by support_grants.id order by audit_events.occurred_at desc, audit_events.id desc) as support_rank')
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

    /**
     * The via = support events in the time of each grant: from its creation to its revocation or expiry, whichever
     * came first (SupportGrant::endsAt).
     *
     * @param  list<string>  $grantIds
     * @return Builder<AuditEvent>
     */
    private function inGrants(array $grantIds): Builder
    {
        return AuditEvent::query()
            ->join('support_grants', function (JoinClause $join): void {
                $join->on('audit_events.occurred_at', '>=', 'support_grants.created_at')
                    ->whereRaw('audit_events.occurred_at <= least(support_grants.expires_at, coalesce(support_grants.revoked_at, support_grants.expires_at))');
            })
            ->whereIn('support_grants.id', $grantIds)
            ->where('audit_events.via', AuditVia::Support);
    }

    /**
     * @param  Collection<int, SupportGrant>  $grants
     * @return list<string>
     */
    private static function ids(Collection $grants): array
    {
        return array_values(array_map(fn (SupportGrant $grant): string => $grant->id, $grants->all()));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
