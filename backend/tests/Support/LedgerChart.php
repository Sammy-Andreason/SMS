<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Models\LedgerAccount;

/** The current school's chart of accounts, for the ledger tests. */
final class LedgerChart
{
    /** The account with $code. */
    public static function account(string $code): LedgerAccount
    {
        return LedgerAccount::query()->where('code', $code)->firstOrFail();
    }

    /**
     * Every account by code. (PHP keys an array by the int of a numeric string, so the template's codes are int keys.)
     *
     * @return array<int|string, LedgerAccount>
     */
    public static function byCode(): array
    {
        return LedgerAccount::query()->orderBy('code')->get()->keyBy('code')->all();
    }
}
