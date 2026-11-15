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
    public function __construct(string $messageKey, string $field = 'form')
    {
        parent::__construct($field, $messageKey);
    }
}
