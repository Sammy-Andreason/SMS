<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use App\Platform\Http\FieldError;

/** ApprovalGuard refused the current user a decision on a document: a field error on `decision`. */
final class ApprovalRefused extends FieldError
{
    public const string PERMISSION = 'approvals.refused.permission';

    public const string MAKER = 'approvals.refused.maker';

    public const string NOT_SUBMITTED = 'approvals.refused.not_submitted';

    public const string NOT_NEEDED = 'approvals.refused.not_needed';

    public function __construct(string $messageKey)
    {
        parent::__construct('decision', $messageKey);
    }
}
