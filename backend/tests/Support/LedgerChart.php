<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\LedgerBooksSetup;
use App\Platform\Settings\Models\SchoolSetting;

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

    /**
     * Sets the current school's switch-over date (D46) straight on its setting row, as Books setup would have saved
     * it (null: not set up). The Poster refuses any date before it, and every date without it.
     */
    public static function switchOverOn(?string $date): void
    {
        $setting = SchoolSetting::query()->where('key', LedgerBooksSetup::SWITCH_OVER_DATE)->first() ?? new SchoolSetting(['key' => LedgerBooksSetup::SWITCH_OVER_DATE]);
        $setting->value = $date;
        $setting->save();
    }
}
