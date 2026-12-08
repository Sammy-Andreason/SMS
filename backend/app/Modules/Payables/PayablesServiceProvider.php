<?php

declare(strict_types=1);

namespace App\Modules\Payables;

use App\Modules\Ledger\Contracts\CashCounts;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Modules\Payables\Console\PostingExamples;
use App\Modules\Payables\Ledger\PayablesAccountUsage;
use App\Modules\Payables\Ledger\PayablesCashCounts;
use App\Modules\Payables\Ledger\PayablesCloseChecks;
use App\Modules\Payables\Ledger\PayablesSourceReferences;
use App\Modules\Payables\Ledger\PayablesSubledgerChecks;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\CashCount;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\Models\Supplier;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class PayablesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // An account a supplier, a bill or a payment names is in use: the ledger never archives it (ArchiveAccount).
        $this->app->tag([PayablesAccountUsage::class], ChartAccounts::USAGE_TAG);
        // Accounts payable per supplier ties to the bills (ledger:verify), and the month close warns of bills waiting.
        $this->app->tag([PayablesSubledgerChecks::class], SubledgerChecks::TAG);
        $this->app->tag([PayablesCloseChecks::class], CloseChecks::TAG);
        // The counts of cash on hand, for the month close's "cash on hand is counted" (G fix wave A).
        $this->app->tag([PayablesCashCounts::class], CashCounts::TAG);
        // A bill payment's bank reference, for Banking's matcher (F3a).
        $this->app->tag([PayablesSourceReferences::class], SourceReferences::TAG);
    }

    public function boot(): void
    {
        // The accountant's sign-off copy of the posting recipes' worked examples (design 10.5; plan G5).
        $this->commands([PostingExamples::class]);
        // The Payables screens' views (`payables::livewire.*`), and Livewire's name for this module's screens.
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'payables');
        Livewire::addNamespace('payables', classNamespace: 'App\\Modules\\Payables\\Livewire');

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'payables.supplier' => Supplier::class,
            'payables.bill' => Bill::class,
            'payables.bill_payment' => BillPayment::class,
            'payables.petty_cash_voucher' => PettyCashVoucher::class,
            'payables.cash_count' => CashCount::class,
        ]);
    }
}
