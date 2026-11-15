<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Models\FeeHead;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;

/**
 * What the current school fixed when it switched fees on (SwitchFeesOn): the fees start month (D53) and whether the
 * template was copied in (its opening balance head, which is never archived, marks it).
 *
 * The start month may change until the first fee charge exists, then never (ruling C1: the day-one correction,
 * since the ledger's reset is blocked once fees are set up). Fee charges arrive in C5b, which makes chargesExist()
 * read them; until then no school has one.
 */
final readonly class FeesStart
{
    public const string START_MONTH = 'fees.start_month';

    public const string OPENING_ARREARS_REMINDERS = 'fees.opening_arrears_reminders';

    public function __construct(private Settings $settings, private BooksSetup $books) {}

    /** The books' switch-over date (D46); null until Books setup is complete, before which fees cannot start. */
    public function switchOverDate(): ?CarbonImmutable
    {
        return $this->books->switchOverDate();
    }

    /** The first month fees are billed for; null until fees are switched on. */
    public function startMonth(): ?CarbonImmutable
    {
        return $this->settings->dateOrNull(self::START_MONTH);
    }

    /** Whether the template's heads and concession types were copied in (once per school). */
    public function isSeeded(): bool
    {
        return FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->exists();
    }

    /** Whether any fee charge exists, which freezes the start month. None can before C5b adds fee_charges. */
    public function chargesExist(): bool
    {
        return false;
    }
}
