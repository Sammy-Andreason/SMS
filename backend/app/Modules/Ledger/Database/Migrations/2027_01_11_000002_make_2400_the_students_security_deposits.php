<?php

declare(strict_types=1);

use App\Modules\Ledger\Support\SecurityDepositsAccount;
use App\Platform\Tenancy\EverySchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /** Each school runs in its own CurrentSchool::run and transaction, which a migration transaction would refuse. */
    public $withinTransaction = false;

    /**
     * In every school, active or not: 2400 becomes the students' security deposits, with `fees.deposit` on it and
     * `fees.deposit_kept` on a new 4295 (pilot plan B2.1, SecurityDepositsAccount::convert()). Through the models, so
     * each change is audited. A school left alone (no chart, no 2400, a 2400 of another kind, or one with journal
     * lines) is logged with its reason; one with lines is given an account of its own by `ledger:security-deposits`
     * when it takes deposits, never here. Idempotent: a school done already is skipped.
     */
    public function up(): void
    {
        EverySchool::each(function (School $school): void {
            $reason = app(SecurityDepositsAccount::class)->convert();

            if ($reason !== null) {
                Log::warning('ledger.security_deposits.left_alone', ['school' => $school->slug, 'reason' => $reason]);
            }
        });
    }

    public function down(): void
    {
        // Nothing: a school may have taken deposits on the account by then.
    }
};
