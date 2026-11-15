<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use InvalidArgumentException;

/**
 * Who may decide one type of document: holders of $permission; only above the money setting $thresholdSetting
 * when it is given (at or below it, submitting approves); and never its maker unless $makerMayApprove (D34: no
 * rule of the fees plan sets it).
 */
final readonly class ApprovalRule
{
    public function __construct(
        public string $permission,
        public ?string $thresholdSetting = null,
        public bool $makerMayApprove = false,
    ) {
        if ($permission === '' || $thresholdSetting === '') {
            throw new InvalidArgumentException('An approval rule names a permission, and a threshold setting or none.');
        }
    }
}
