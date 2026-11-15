<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Platform\Http\FieldError;

/**
 * CreateFiscalYear's refusal of a year that is made already: its start falls on or before the latest year's end,
 * or another create (the job, the setup screen) committed it first. EnsureNextFiscalYear takes it as done.
 */
final class FiscalYearAlreadyMade extends FieldError
{
    public static function notNext(): self
    {
        return new self('starts_on', 'ledger.fiscal_year.not_next');
    }

    public static function overlaps(): self
    {
        return new self('starts_on', 'ledger.fiscal_year.overlaps');
    }
}
