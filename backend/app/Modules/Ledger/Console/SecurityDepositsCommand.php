<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Console;

use App\Modules\Ledger\Support\SecurityDepositsAccount;
use App\Platform\Tenancy\Console\SchoolCommand;
use App\Platform\Tenancy\Models\School;

/**
 * `ledger:security-deposits --school=<slug>`: gives a school its account for the students' security deposits (pilot
 * plan B2.1). Converts its 2400 as the migration does (SecurityDepositsAccount::convert()); where it cannot (no 2400,
 * a 2400 that is no plain liability or another mapping key's, or one with entries: SEPARATE_WHEN), adds an account of
 * the school's own instead (addSeparate()). Prints what it did; a school left alone for any other reason (no chart, a
 * fees.deposit sharing its account with another key) exits non-zero. Safe to run again.
 */
final class SecurityDepositsCommand extends SchoolCommand
{
    protected $signature = 'ledger:security-deposits';

    protected $description = 'Give a school its account for students\' security deposits, converting 2400 or adding one of its own';

    protected function handleForSchool(School $school): int
    {
        $deposits = app(SecurityDepositsAccount::class);
        $reason = $deposits->convert();

        if (in_array($reason, SecurityDepositsAccount::SEPARATE_WHEN, true)) {
            $this->components->info(__('ledger.security_deposits.separate', ['school' => $school->slug, 'account' => $deposits->addSeparate()->label()]));
        } elseif ($reason !== null) {
            $this->components->error(__('ledger.security_deposits.left_alone', ['school' => $school->slug, 'reason' => $reason]));

            return self::FAILURE;
        } else {
            $this->components->info(__('ledger.security_deposits.done', ['school' => $school->slug, 'account' => $deposits->held()?->label() ?? '']));
        }

        if ($deposits->kept() === null) {
            $this->components->warn(__('ledger.security_deposits.no_kept_account', ['school' => $school->slug]));
        }

        return self::SUCCESS;
    }
}
