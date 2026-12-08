<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Models\FiscalPeriod;

/**
 * A month's close checklist (design 3.12, 3.15; plan G4, M13): the Ledger's own items (LedgerCloseChecks), then every
 * CloseChecks tagged `ledger.close_checks` (Fees, Payables, Banking) whose module the school has ever switched on, on
 * now or switched off after use (TaggedOnModules; final review I-3); a module never switched on is not asked at all. Each result says whether it passed and whether a failure blocks the close
 * or only warns, as its module declares it. Read-only: the screen shows it, and ClosePeriod runs it again after it has
 * locked the month.
 */
final readonly class CloseChecklist
{
    public function __construct(private LedgerCloseChecks $ledger, private TaggedOnModules $tagged) {}

    /** @return list<CloseCheckResult> */
    public function run(FiscalPeriod $period): array
    {
        $results = $this->ledger->forPeriod($period);

        foreach ($this->tagged->of(CloseChecks::TAG, CloseChecks::class) as $checks) {
            array_push($results, ...$checks->forMonth($period->starts_on));
        }

        return $results;
    }

    /** What a person reads for the check named $name (`ledger.close.check.<name>`; the name itself when it has none). */
    public static function label(string $name): string
    {
        $key = "ledger.close.check.{$name}";
        $label = __($key);

        return is_string($label) && $label !== $key ? $label : $name;
    }
}
