<?php

declare(strict_types=1);

namespace App\Modules\Banking\Jobs;

use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Models\BankAccount;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;

/**
 * Runs the matcher (design 9.1, D45; plan F3a) in one school, set by SchoolJob's middleware from the payload: for one
 * bank's details row after a statement is imported (MatchImportedStatement), or for every live bank of the school
 * nightly (routes/console.php, ForEachSchool for the schools with Banking on). Nothing is done when Banking was
 * switched off meanwhile, or the bank's row is gone. Safe to run twice: a run only adds matches for lines still
 * unmatched. Each bank's run that made anything writes one audit event with its counts, none when it did nothing
 * (RunMatcher); a bank that fails stops no other, and the job then fails.
 */
final class MatchBankLinesJob extends SchoolJob
{
    public const string SCHEDULE = 'banking:match-nightly';

    public function __construct(public readonly ?string $bankAccountId = null)
    {
        parent::__construct();
        $this->onQueue(Queues::DEFAULT);
    }

    public function handle(RunMatcher $matcher, SchoolModules $modules): void
    {
        if (! $modules->isOn('banking')) {
            return;
        }
        if ($this->bankAccountId === null) {
            $matcher->all();

            return;
        }
        $bank = BankAccount::query()->find($this->bankAccountId);
        if ($bank !== null) {
            $matcher->handle($bank);
        }
    }
}
