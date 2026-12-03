<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SubledgerCheck;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Platform\Money\Money;
use App\Platform\Settings\SchoolModules;

/**
 * Fees' tie-outs to the books (tagged `ledger.subledger_checks`, plan N9; ledger:verify runs them): "Fees receivable
 * per student equals the sum of that student's outstanding charges" (design 10.2, property 2), in both directions,
 * from one read of every student's balance (PartyBalances::balances) and one of every student's outstanding
 * (Queries\Outstanding), so a balance for a student Fees has no charge for is found too. C7a adds advance.
 *
 * A school that has never switched fees on has no fees subledger to tie: nothing of Fees posts there, and Fees
 * receivable is the ledger's own to check. Once fees were switched on (a switch row, off or on), it is checked; and
 * where Books setup is not complete it fails closed: any charge there is a finding.
 */
final readonly class FeesSubledgerChecks implements SubledgerCheck, SubledgerChecks
{
    public const string RECEIVABLE = 'fees.receivable_per_student';

    public function __construct(private PartyBalances $balances, private SchoolModules $modules, private BooksSetup $books) {}

    public function checks(): array
    {
        return $this->modules->row('fees') === null ? [] : [$this];
    }

    public function name(): string
    {
        return self::RECEIVABLE;
    }

    public function run(): array
    {
        // Fail closed: with no books there are no balances to tie to, so charges there are a finding of their own.
        if (! $this->books->isComplete()) {
            return FeeCharge::query()->exists() ? [new Finding(self::RECEIVABLE, (string) __('fees.verify.books_not_set_up'))] : [];
        }

        $balances = $this->balances->balances(ChargeIssued::RECEIVABLE, PartyKind::Student);
        $owed = Outstanding::perStudent();

        $findings = [];
        foreach (array_keys($owed + $balances) as $studentId) {
            $outstanding = $owed[$studentId] ?? Money::zero();
            $balance = $balances[$studentId] ?? Money::zero();
            if (! $balance->equals($outstanding)) {
                $findings[] = new Finding(self::RECEIVABLE, (string) __('fees.verify.receivable_differs', [
                    'student' => $studentId, 'outstanding' => $outstanding->format(), 'balance' => $balance->format(),
                ]));
            }
        }

        return $findings;
    }
}
