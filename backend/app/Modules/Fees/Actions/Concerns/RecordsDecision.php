<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Http\FieldError;
use BackedEnum;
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

    /**
     * A document decided only while it still waits (C10a's requests, C10b's refunds): refused with $decided unless
     * $waiting (read under the caller's lock: a second click, or another approver first, finds it decided), then
     * recordDecision() moving its status to $approved or $rejected as $decision says.
     *
     * @template TDocument of Model&Approvable
     *
     * @param  TDocument  $locked
     * @return TDocument
     */
    private static function decideWaiting(ApprovalGuard $guard, Model&Approvable $locked, bool $waiting, FieldError $decided, ApprovalDecision $decision, BackedEnum $approved, BackedEnum $rejected, ?string $reason): Model&Approvable
    {
        if (! $waiting) {
            throw $decided;
        }

        return self::recordDecision($guard, $locked, $decision, ['status' => $decision === ApprovalDecision::Approved ? $approved : $rejected], $reason);
    }
}
