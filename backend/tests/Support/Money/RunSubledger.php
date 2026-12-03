<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SubledgerCheck;
use App\Modules\Ledger\Contracts\SubledgerChecks;

/**
 * The money property run's own record of what each student owes ($owed, chhetrum by student id), kept by the run from
 * what each step did (MoneyProperty::generated(), paid(), adjusted() ...), apart from Fees' own reading of its rows:
 * tied to Fees receivable per student in both directions (one read of every student's balance). install() binds and
 * tags it in this test's application, so ledger:verify runs it beside Fees' own checks.
 */
final class RunSubledger implements SubledgerCheck, SubledgerChecks
{
    public const string CHECK = 'money_property.receivable_per_student';

    /** @var array<string, int> */
    public array $owed = [];

    public static function install(): self
    {
        $subledger = new self;
        // Tagged once per application (review M9): a later run in the same test replaces the instance, and the tag
        // resolves it afresh; tagging again would run the check once more for every run so far.
        $tagged = app()->bound(self::class);
        app()->instance(self::class, $subledger);
        if (! $tagged) {
            app()->tag([self::class], SubledgerChecks::TAG);
        }

        return $subledger;
    }

    public function checks(): array
    {
        return [$this];
    }

    public function name(): string
    {
        return self::CHECK;
    }

    public function run(): array
    {
        $balances = app(PartyBalances::class)->balances(ChargeIssued::RECEIVABLE, PartyKind::Student);
        $findings = [];
        foreach (array_keys($this->owed + $balances) as $studentId) {
            $owed = $this->owed[$studentId] ?? 0;
            $balance = isset($balances[$studentId]) ? $balances[$studentId]->chhetrum : 0;
            if ($balance !== $owed) {
                $findings[] = new Finding(self::CHECK, "Student {$studentId} owes {$owed} by the run's record, {$balance} on Fees receivable.");
            }
        }

        return $findings;
    }
}
