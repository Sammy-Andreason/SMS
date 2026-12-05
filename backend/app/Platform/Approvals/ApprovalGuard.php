<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use App\Platform\Authorization\AccessContext;
use App\Platform\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use LogicException;

/**
 * The approval checks of ARCHITECTURE 3.13. The submit Action asks needsApproval() (no: it approves at once under
 * the submitter's name); every approve and reject Action calls assertMayDecide() first. Both read the request's
 * access only: with none bound for the signed-in user (a job, the console), nobody may decide.
 */
final readonly class ApprovalGuard
{
    public function __construct(private Settings $settings) {}

    /**
     * Refuses unless the current user holds the rule's permission and is not the document's maker (D34: even
     * holding both the maker's and the approver's roles). The threshold is not asked again: it was settled at
     * submit, so a document waiting for a decision stays decidable when the school's limit changes.
     *
     * @throws ApprovalRefused
     */
    public function assertMayDecide(Approvable $document): void
    {
        $rule = $document->approvalRule();

        if (! AccessContext::currentCan($rule->permission)) {
            throw new ApprovalRefused(ApprovalRefused::PERMISSION);
        }

        $maker = $document->makerUserId() ?? throw new ApprovalRefused(ApprovalRefused::NOT_SUBMITTED);

        if (! $rule->makerMayApprove && $maker === Auth::id()) {
            throw new ApprovalRefused(ApprovalRefused::MAKER);
        }
    }

    /**
     * Whether a document being submitted must wait for a decision: always, unless its rule has a threshold and its
     * amount is at or below the school's setting as it is now. And always when any of $makers (everyone who made the
     * document: its author, editors and submitter) is the user who last changed that setting (accounting plan M9,
     * E2a review I1): a maker never lowers the bar for their own document by moving the limit. Only the submit Action
     * asks, under Settings::lockWrites() so no save moves the setting meanwhile.
     *
     * @param  list<string>  $makers
     */
    public function needsApproval(Approvable $document, array $makers = []): bool
    {
        $setting = $document->approvalRule()->thresholdSetting;

        if ($setting === null || ($makers !== [] && in_array($this->settings->lastChangedBy($setting), $makers, true))) {
            return true;
        }

        $amount = $document->approvalAmount()
            ?? throw new LogicException($document::class.' has a threshold rule but no amount to compare with it.');

        return $amount->compare($this->settings->money($setting)) > 0;
    }
}
