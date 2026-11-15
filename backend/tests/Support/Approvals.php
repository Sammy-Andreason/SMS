<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Approvals\ApprovalRefused;

/**
 * Test helper for the approval guard.
 */
final class Approvals
{
    /** The message key ApprovalGuard::assertMayDecide refuses $document with (always on `decision`), or null when it allows it. */
    public static function refusal(Approvable $document): ?string
    {
        try {
            app(ApprovalGuard::class)->assertMayDecide($document);
        } catch (ApprovalRefused $refused) {
            expect($refused->field)->toBe('decision');

            return $refused->messageKey;
        }

        return null;
    }
}
