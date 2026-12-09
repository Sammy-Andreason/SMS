<?php

declare(strict_types=1);

namespace App\Modules\Banking;

use App\Modules\Banking\Console\PostingExamples;
use App\Modules\Banking\Events\StatementImported;
use App\Modules\Banking\Ledger\BankingAccountUsage;
use App\Modules\Banking\Ledger\BankingCloseChecks;
use App\Modules\Banking\Ledger\BankingSourceReferences;
use App\Modules\Banking\Listeners\MatchImportedStatement;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\BankLineSetAside;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Support\MatchFromForm;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Platform\Ui\Contracts\BankLineMatch;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class BankingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // An account a transfer or an adjustment names is in use: the ledger never archives it (ArchiveAccount).
        $this->app->tag([BankingAccountUsage::class], ChartAccounts::USAGE_TAG);
        // A transfer's bank reference, for the matcher (F3a).
        $this->app->tag([BankingSourceReferences::class], SourceReferences::TAG);
        // Every live bank reconciled as of the month's last day, a warning at the close (F4, D43).
        $this->app->tag([BankingCloseChecks::class], CloseChecks::TAG);
        // Fees' Record payment and Payables' Pay bills, opened from a statement line, have it matched here (live test M4).
        $this->app->bind(BankLineMatch::class, MatchFromForm::class);
    }

    public function boot(): void
    {
        // The accountant's sign-off copy of the posting recipes' worked examples (design 10.5; plan G5).
        $this->commands([PostingExamples::class]);
        // The Banking screens' views (`banking::livewire.*`), and Livewire's name for this module's screens.
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'banking');
        Livewire::addNamespace('banking', classNamespace: 'App\\Modules\\Banking\\Livewire');

        // The matcher runs after each import (F3a): the listener queues it for the statement's bank.
        Event::listen(StatementImported::class, MatchImportedStatement::class);

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'banking.bank_account' => BankAccount::class,
            'banking.transfer' => MoneyTransfer::class,
            'banking.adjustment' => BankAdjustment::class,
            'banking.statement' => BankStatement::class,
            'banking.match' => BankMatch::class,
            'banking.reconciliation' => BankReconciliation::class,
            'banking.line_set_aside' => BankLineSetAside::class,
        ]);
    }
}
