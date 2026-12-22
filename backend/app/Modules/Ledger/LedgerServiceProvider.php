<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

use App\Modules\Ledger\Console\ResetBooksSetupCommand;
use App\Modules\Ledger\Console\SecurityDepositsCommand;
use App\Modules\Ledger\Console\VerifyLedger;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingExampleSheets;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Modules\Ledger\Documents\PostingExampleSheet;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningEntry;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\Posting\LedgerPoster;
use App\Modules\Ledger\Support\DraftAccountUsage;
use App\Modules\Ledger\Support\JournalAccountUsage;
use App\Modules\Ledger\Support\LedgerAccountTotals;
use App\Modules\Ledger\Support\LedgerBooksSetup;
use App\Modules\Ledger\Support\LedgerChartAccounts;
use App\Modules\Ledger\Support\LedgerMoneyAccounts;
use App\Modules\Ledger\Support\LedgerMoneyLines;
use App\Modules\Ledger\Support\LedgerPartyBalances;
use App\Modules\Ledger\Support\LedgerPeriods;
use App\Modules\Ledger\Support\LedgerSourceJournals;
use App\Modules\Ledger\Support\LedgerSourceReferences;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class LedgerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Fees (and later Payables, Banking) find accounts through this contract, never the models.
        $this->app->bind(ChartAccounts::class, LedgerChartAccounts::class);
        // The one way money reaches the books, and what the posting modules read of them.
        $this->app->bind(Poster::class, LedgerPoster::class);
        $this->app->bind(Periods::class, LedgerPeriods::class);
        $this->app->bind(MoneyAccounts::class, LedgerMoneyAccounts::class);
        $this->app->bind(PartyBalances::class, LedgerPartyBalances::class);
        $this->app->bind(SourceJournals::class, LedgerSourceJournals::class);
        // The journal lines on a money account, for Banking's matching and reconciliation (F3a, M2).
        $this->app->bind(MoneyLines::class, LedgerMoneyLines::class);
        // What one account moved over a range of days (C14: the fee reports' ties to the books).
        $this->app->bind(AccountTotals::class, LedgerAccountTotals::class);
        // Whether Books setup is done; feature modules that need the ledger ask it in their readiness.
        $this->app->bind(BooksSetup::class, LedgerBooksSetup::class);
        $this->app->bind(PostingExampleSheets::class, PostingExampleSheet::class);
        // An account with posted lines is in use, as a fee head's account is (ArchiveAccount asks every tagged usage);
        // so is one on a manual journal waiting for, or holding, the principal's approval (phase L review I2c).
        $this->app->tag([JournalAccountUsage::class, DraftAccountUsage::class], ChartAccounts::USAGE_TAG);
        // The references of the items outstanding at switch-over, for Banking's matcher (Phase F review I-3).
        $this->app->tag([LedgerSourceReferences::class], SourceReferences::TAG);

        $this->commands([VerifyLedger::class, ResetBooksSetupCommand::class, SecurityDepositsCommand::class]);
    }

    public function boot(): void
    {
        // The Books setup screen's views (`ledger::livewire.*`), and Livewire's name for this module's screens.
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'ledger');
        Blade::anonymousComponentPath(__DIR__.'/Resources/views/components', 'ledger');
        Livewire::addNamespace('ledger', classNamespace: 'App\\Modules\\Ledger\\Livewire');

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'ledger.account' => LedgerAccount::class,
            'ledger.account_mapping' => AccountMapping::class,
            'ledger.fiscal_year' => FiscalYear::class,
            // `ledger.period`, so its close and reopen audit as ledger.period.closed and ledger.period.reopened.
            'ledger.period' => FiscalPeriod::class,
            'ledger.journal_draft' => JournalDraft::class,
            // `ledger.budget`, so its approval audits as ledger.budget.approved (design 6.4).
            'ledger.budget' => Budget::class,
            'ledger.opening_figure' => OpeningFigure::class,
            'ledger.opening_entry' => OpeningEntry::class,
            'ledger.outstanding_list' => OutstandingList::class,
            'ledger.outstanding_item' => OutstandingItem::class,
        ]);
    }
}
