<?php

declare(strict_types=1);

namespace App\Modules\Payables;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Payables\Ledger\PayablesAccountUsage;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\Supplier;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class PayablesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // An account a supplier or a bill names is in use: the ledger never archives it (ArchiveAccount).
        $this->app->tag([PayablesAccountUsage::class], ChartAccounts::USAGE_TAG);
    }

    public function boot(): void
    {
        // The Payables screens' views (`payables::livewire.*`), and Livewire's name for this module's screens.
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'payables');
        Livewire::addNamespace('payables', classNamespace: 'App\\Modules\\Payables\\Livewire');

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'payables.supplier' => Supplier::class,
            'payables.bill' => Bill::class,
        ]);
    }
}
