<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\JournalAccountUsage;
use App\Modules\Ledger\Support\LedgerChartAccounts;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class LedgerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Fees (and later Payables, Banking) find accounts through this contract, never the models.
        $this->app->bind(ChartAccounts::class, LedgerChartAccounts::class);
        // An account with posted lines is in use, as a fee head's account is (ArchiveAccount asks every tagged usage).
        $this->app->tag([JournalAccountUsage::class], ChartAccounts::USAGE_TAG);
    }

    public function boot(): void
    {
        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'ledger.account' => LedgerAccount::class,
            'ledger.account_mapping' => AccountMapping::class,
            'ledger.fiscal_year' => FiscalYear::class,
            // `ledger.period`, so its close and reopen audit as ledger.period.closed and ledger.period.reopened.
            'ledger.period' => FiscalPeriod::class,
        ]);
    }
}
