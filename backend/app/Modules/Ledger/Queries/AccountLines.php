<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Models\JournalLine;

/** What the posted lines say about an account, in the current school. */
final class AccountLines
{
    /** Whether any journal line is on the account (a balance needs one, so none means no balance either). */
    public static function exist(string $accountId): bool
    {
        return JournalLine::query()->where('account_id', $accountId)->exists();
    }
}
