<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Platform\Settings\SchoolModules;

/**
 * Fees' tie-outs to the books (tagged `ledger.subledger_checks`, plan N9; ledger:verify runs them), each per student
 * and in both directions (PerStudentTie), from one read of every student's balance on the control account
 * (PartyBalances::balances) and one of what Fees says (Queries\Outstanding), so a balance for a student Fees has nothing for is found too:
 * "Fees receivable per student equals the sum of that student's outstanding charges" (design 10.2, property 2), and
 * (C7a) "Fees received in advance per student equals that student's unallocated payment money" (property 3), less the
 * refunds paid (C10b: a refund posts when it is paid, so one waiting or approved is still the books' advance).
 *
 * A school that has never switched fees on has no fees subledger to tie: nothing of Fees posts there, and the control
 * accounts are the ledger's own to check. Once fees were switched on (a switch row, off or on), they are checked; and
 * where Books setup is not complete they fail closed: any charge, or any payment, there is a finding.
 */
final readonly class FeesSubledgerChecks implements SubledgerChecks
{
    public const string RECEIVABLE = 'fees.receivable_per_student';

    public const string ADVANCE = 'fees.advance_per_student';

    public function __construct(private PartyBalances $balances, private SchoolModules $modules, private BooksSetup $books) {}

    public function checks(): array
    {
        if ($this->modules->row('fees') === null) {
            return [];
        }

        return [
            new PerStudentTie(self::RECEIVABLE, ChargeIssued::RECEIVABLE, 'fees.verify.receivable_differs', 'outstanding',
                fn (): bool => FeeCharge::query()->exists(), Outstanding::perStudent(...), $this->balances, $this->books),
            new PerStudentTie(self::ADVANCE, PaymentRecorded::ADVANCE, 'fees.verify.advance_differs', 'held',
                fn (): bool => FeePayment::query()->exists(), fn (): array => Outstanding::advancePerStudent(RefundStatus::booked()), $this->balances, $this->books),
        ];
    }
}
