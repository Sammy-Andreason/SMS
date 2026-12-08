<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use Illuminate\Contracts\Container\Container;

/**
 * A month's close checklist (design 3.12, 3.15; plan G4, M13): the Ledger's own items (LedgerCloseChecks), then every
 * CloseChecks tagged `ledger.close_checks` (Fees, Payables, Banking) whose module is on in the school; a module that is
 * off is not asked at all. Each result says whether it passed and whether a failure blocks the close or only warns, as
 * its module declares it. Read-only: the screen shows it, and ClosePeriod runs it again after it has locked the month.
 */
final readonly class CloseChecklist
{
    public function __construct(private Container $container, private LedgerCloseChecks $ledger, private ModuleList $modules, private SchoolModules $on) {}

    /** @return list<CloseCheckResult> */
    public function run(FiscalPeriod $period): array
    {
        $results = $this->ledger->forPeriod($period);

        /** @var iterable<CloseChecks> $tagged */
        $tagged = $this->container->tagged(CloseChecks::TAG);
        foreach ($tagged as $checks) {
            $module = $this->moduleOf($checks);
            if ($module !== null && ! $this->on->isOn($module)) {
                continue;
            }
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

    /**
     * The key of the module $checks belongs to: the module whose directory its class lives in (`App\Modules\Fees\...`
     * is the module in `app/Modules/Fees`); null for a class outside every module (always asked).
     */
    private function moduleOf(CloseChecks $checks): ?string
    {
        $parts = explode('\\', $checks::class);
        if (count($parts) < 3 || $parts[0] !== 'App' || $parts[1] !== 'Modules') {
            return null;
        }

        foreach ($this->modules->all as $manifest) {
            if (basename($manifest->path) === $parts[2]) {
                return $manifest->key;
            }
        }

        return null;
    }
}
