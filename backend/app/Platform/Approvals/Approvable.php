<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use App\Platform\Money\Money;

/**
 * A document that is approved or rejected (ARCHITECTURE 3.13): its table has the approvable() columns, and its
 * approve Action asks ApprovalGuard first. The approvals guard rail runs every model
 * implementing it through maker, permission and threshold.
 */
interface Approvable
{
    /** Who may decide it, above which amount, and whether its maker may (never, unless the rule says so). */
    public function approvalRule(): ApprovalRule;

    /** The user who submitted it (`submitted_by_user_id`), or null while nobody has. */
    public function makerUserId(): ?string;

    /** The amount the rule's threshold is compared with, or null for a rule with no threshold. */
    public function approvalAmount(): ?Money;
}
