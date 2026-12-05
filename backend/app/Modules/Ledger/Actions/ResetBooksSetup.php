<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\Queries\SetupQueries;
use App\Modules\Ledger\Support\LedgerBooksSetup;
use App\Platform\Audit\AuditWriter;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Contracts\Container\Container;

/**
 * Takes the current school's books back to the state before Books setup (Phase B review I7), for a start month or
 * switch-over date mistyped before go-live: the financial years and their months, the chart and its mappings, the
 * switch-over date (SaveSetting::clearForReset) and the ledger's module switch (SwitchModule::forgetAtReset, so setup
 * switches it on again, R2) are removed, each audited as its own delete, and the whole as `ledger.books.reset` with
 * $reason, in the school's log and the platform owner's. Run by the platform owner from the console only
 * (ledger:reset-books): it refuses outside the console (`ledger.books.reset.console_only`) and checks no permission,
 * and an architecture rule keeps it, SaveSetting::clearForReset and SwitchModule::forgetAtReset to console commands.
 *
 * Refused unless Books setup is complete (`ledger.books.not_set_up`); while any journal exists or the journal
 * counter has handed out a number (`ledger.books.reset.posted`); while any month has been closed, since its events
 * are insert-only and keep the month (`ledger.books.reset.months_closed`); while a module's AccountUsage uses an
 * account (`ledger.books.reset.accounts_in_use`); while a module that requires the ledger has a switch row
 * (`settings.module.required_by`); and with a blank reason (`reason`, `ledger.books.reset.reason_required`). Every
 * month is locked FOR UPDATE first, after the school's financial-years lock (SetupQueries::lockFiscalYears), so a posting in progress (FOR SHARE on its month) either commits before the
 * checks, and is seen, or waits and then finds no month.
 *
 * A delete of rows despite O12: those rows are setup (Config and Master) that no journal ever used, removed only
 * while nothing is posted, by the owner and audited row by row; O12 forbids a screen that deletes, and the books'
 * facts, which this never touches.
 */
final readonly class ResetBooksSetup
{
    public const string AUDIT = 'ledger.books.reset';

    public function __construct(
        private CurrentSchool $current,
        private BooksSetup $books,
        private SaveSetting $saveSetting,
        private SwitchModule $switchModule,
        private AuditWriter $audit,
        private Container $container,
    ) {}

    public function handle(string $reason): void
    {
        $school = $this->current->require();

        $reason = trim($reason);
        if ($reason === '') {
            throw new FieldError('reason', 'ledger.books.reset.reason_required');
        }

        if (! app()->runningInConsole()) {
            throw new FieldError('form', 'ledger.books.reset.console_only');
        }

        Transactions::run(function () use ($school, $reason): void {
            // The school's setting writes first, as SubmitBill takes them before the month it posts in (plan lock
            // order step 1; E2a review m7): the switch-over date is cleared under the same lock at the end.
            app(Settings::class)->lockWrites();
            // Then the years' lock, as every create of a year takes it: a year the nightly job is making is
            // committed and seen, or waits for this. Then the months, which a posting holds FOR SHARE.
            SetupQueries::lockFiscalYears($school->id);
            $periods = FiscalPeriod::query()->lockForUpdate()->get();

            $switchOver = $this->books->switchOverDate() ?? throw new FieldError('form', 'ledger.books.not_set_up');
            if (Journal::query()->exists() || SetupQueries::journalNumbersTaken()) {
                throw new FieldError('form', 'ledger.books.reset.posted');
            }
            if (LedgerPeriodEvent::query()->exists()) {
                throw new FieldError('form', 'ledger.books.reset.months_closed');
            }

            $accounts = LedgerAccount::query()->get();
            foreach ($accounts as $account) {
                if ($this->usedByAModule($account->id)) {
                    throw new FieldError('form', 'ledger.books.reset.accounts_in_use');
                }
            }

            $years = FiscalYear::query()->orderBy('starts_on')->get();
            $mappings = AccountMapping::query()->get();
            $before = [
                'switch_over_date' => $switchOver->toDateString(),
                'years' => array_values($years->pluck('name')->all()),
                'accounts' => $accounts->count(),
                'mappings' => $mappings->count(),
            ];

            $this->switchModule->forgetAtReset('ledger');
            foreach ([...$mappings->all(), ...$periods->all(), ...$years->all(), ...self::leavesFirst(array_values($accounts->all()))] as $row) {
                $row->withAuditReason($reason);
                $row->delete();
            }
            $this->saveSetting->clearForReset(LedgerBooksSetup::SWITCH_OVER_DATE, $reason);

            $this->audit->record(self::AUDIT, before: $before, reason: $reason);
            $this->audit->recordPlatform(self::AUDIT, $school->id, before: $before, reason: $reason);
        });
    }

    private function usedByAModule(string $accountId): bool
    {
        foreach ($this->container->tagged(ChartAccounts::USAGE_TAG) as $usage) {
            if ($usage instanceof AccountUsage && $usage->usesAccount($accountId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * $accounts ordered so every account comes before its group (the parent key restricts a group's delete).
     *
     * @param  list<LedgerAccount>  $accounts
     * @return list<LedgerAccount>
     */
    private static function leavesFirst(array $accounts): array
    {
        $parents = [];
        foreach ($accounts as $account) {
            $parents[$account->id] = $account->parent_id;
        }
        usort($accounts, fn (LedgerAccount $a, LedgerAccount $b): int => self::depth($parents, $b->id) <=> self::depth($parents, $a->id));

        return $accounts;
    }

    /**
     * How many groups are above $id.
     *
     * @param  array<string, string|null>  $parents  account id => its group's id
     */
    private static function depth(array $parents, string $id): int
    {
        $levels = 0;
        for ($parent = $parents[$id] ?? null; $parent !== null; $parent = $parents[$parent] ?? null) {
            $levels++;
        }

        return $levels;
    }
}
