<?php

declare(strict_types=1);

namespace App\Modules\Banking;

use App\Modules\Banking\Ledger\BankingAccountUsage;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Ledger\Contracts\ChartAccounts;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class BankingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // An account a transfer or an adjustment names is in use: the ledger never archives it (ArchiveAccount).
        $this->app->tag([BankingAccountUsage::class], ChartAccounts::USAGE_TAG);
    }

    public function boot(): void
    {
        // The Banking screens' views (`banking::livewire.*`), and Livewire's name for this module's screens.
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'banking');
        Livewire::addNamespace('banking', classNamespace: 'App\\Modules\\Banking\\Livewire');

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'banking.bank_account' => BankAccount::class,
            'banking.transfer' => MoneyTransfer::class,
            'banking.adjustment' => BankAdjustment::class,
            'banking.statement' => BankStatement::class,
        ]);
    }
}
