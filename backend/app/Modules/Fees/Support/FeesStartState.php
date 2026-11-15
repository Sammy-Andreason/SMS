<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;

/**
 * Where the current school stands with starting fees (SwitchFeesOn): the books' switch-over date, the fees start
 * month (D53), whether the template was copied in (its opening balance head, never archived, marks it), and whether
 * the start month is frozen.
 *
 * Ruling C1: the start month may be corrected by re-running the start page until the first fee enrolment, which
 * bakes it into billing_from (EnsureFeeEnrolment); then it is frozen. Both read under the school's fees-start lock
 * (Queries\FeeEnrolmentLocks::feesStart), so the answer a caller acts on inside that lock stays true until it commits.
 */
final readonly class FeesStartState
{
    public const string START_MONTH = 'fees.start_month';

    public const string OPENING_ARREARS_REMINDERS = 'fees.opening_arrears_reminders';

    public function __construct(private Settings $settings, private BooksSetup $books) {}

    /** Null until Books setup is complete, before which fees cannot start. */
    public function switchOverDate(): ?CarbonImmutable
    {
        return $this->books->switchOverDate();
    }

    /** Null until the start page has run. */
    public function startMonth(): ?CarbonImmutable
    {
        return $this->settings->dateOrNull(self::START_MONTH);
    }

    public function isSeeded(): bool
    {
        return FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->exists();
    }

    /**
     * Whether a fee enrolment exists, which freezes the start month (any row: a fee enrolment never goes, and
     * fee_charges come after one). SwitchFeesOn asks it under the fees-start lock.
     */
    public function isFrozen(): bool
    {
        return FeeEnrolment::query()->exists();
    }
}
