<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Http\FieldError;

/**
 * The ledger refused a posting (a closed month, a mapping not set up, a source posted with other content): a field
 * error, so the calling Action's screen shows it under the date (`entry_date`) or over the form (`form`).
 */
final class PostingRefused extends FieldError
{
    /**
     * @param  bool  $noMonth  refused because the date is in no month of the books at all (its financial year is not
     *                         made yet), not because its month is closed; the message is the same
     *                         (`ledger.period_closed`), so a caller that does not ask sees no difference
     */
    public function __construct(string $messageKey, string $field = 'form', public readonly bool $noMonth = false)
    {
        parent::__construct($field, $messageKey);
    }
}
