<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * A fee document's decision, written once it is locked (design 6.3; ARCHITECTURE 3.13): ApprovalGuard asked first
 * (the permission, never the maker, D34), then the approval columns (who decided, when, how, and why when a reason
 * is given) and the document's own columns that follow from it ($moves: its status), saved with the reason on its
 * audit event. Each approvable Fees document's Actions lock it their way and call this (concessions now; C10a's
 * requests and C10b's refunds next).
 */
trait RecordsDecision
{
    /**
     * @template TDocument of Model&Approvable
     *
     * @param  TDocument  $locked
     * @param  array<string, mixed>  $moves
     * @return TDocument
     */
    private static function recordDecision(ApprovalGuard $guard, Model&Approvable $locked, ApprovalDecision $decision, array $moves, ?string $reason): Model&Approvable
    {
        $guard->assertMayDecide($locked);

        $locked->forceFill([
            'decided_by_user_id' => Auth::id(),
            'decided_at' => now(),
            'decision' => $decision,
            'decision_reason' => $reason,
            ...$moves,
        ]);
        // Every approvable document is Master, so Auditable (AuditCoverageTest): the reason goes on its event.
        if (method_exists($locked, 'withAuditReason')) {
            $locked->withAuditReason($reason);
        }
        $locked->save();

        return $locked;
    }
}
