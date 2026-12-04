<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Jobs\VerifyLedgerJob;
use App\Platform\Audit\Models\AuditEvent;
use Carbon\CarbonImmutable;

/**
 * The last nightly check of the current school's books (VerifyLedgerJob writes `ledger.verify.passed` or
 * `ledger.verify.failed` to the school's audit log): whether it passed, and when. The journals screen shows a failure
 * as a banner (fees plan B5 carry). Null before the first check.
 */
final class VerifyStatus
{
    /** @return array{passed: bool, at: CarbonImmutable}|null */
    public static function latest(): ?array
    {
        $event = AuditEvent::query()
            ->whereIn('action', [VerifyLedgerJob::PASSED, VerifyLedgerJob::FAILED])
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->first(['action', 'occurred_at']);

        return $event === null ? null : [
            'passed' => $event->action === VerifyLedgerJob::PASSED,
            'at' => $event->occurred_at->toImmutable(),
        ];
    }
}
