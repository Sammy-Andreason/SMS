<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use App\Platform\Authorization\AccessContext;
use App\Platform\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use LogicException;

/**
 * The one check every approve and reject Action makes first (ARCHITECTURE 3.13). It reads the request's access
 * only: with none bound for the signed-in user (a job, the console), nobody may decide.
 */
final readonly class ApprovalGuard
{
    public function __construct(private Settings $settings) {}

    /**
     * Refuses unless the current user holds the rule's permission, is not the document's maker (D34: even holding
     * both the maker's and the approver's roles), and the document needs approval at all.
     *
     * @throws ApprovalRefused
     */
    public function assertMayDecide(Approvable $document): void
    {
        $rule = $document->approvalRule();
        $access = AccessContext::current();

        if ($access === null || $access->userId !== Auth::id() || ! $access->can($rule->permission)) {
            throw new ApprovalRefused(ApprovalRefused::PERMISSION);
        }

        $maker = $document->makerUserId();

        if ($maker === null) {
            throw new ApprovalRefused(ApprovalRefused::NOT_SUBMITTED);
        }

        if (! $rule->makerMayApprove && $maker === $access->userId) {
            throw new ApprovalRefused(ApprovalRefused::MAKER);
        }

        if (! $this->needsApproval($document)) {
            throw new ApprovalRefused(ApprovalRefused::NOT_NEEDED);
        }
    }

    /**
     * Whether the document waits for a decision: always, unless its rule has a threshold and its amount is at or
     * below the school's setting (then the submit Action approves it under the submitter's name).
     */
    public function needsApproval(Approvable $document): bool
    {
        $setting = $document->approvalRule()->thresholdSetting;

        if ($setting === null) {
            return true;
        }

        $amount = $document->approvalAmount()
            ?? throw new LogicException($document::class.' has a threshold rule but no amount to compare with it.');

        return $amount->compare($this->settings->money($setting)) > 0;
    }
}
