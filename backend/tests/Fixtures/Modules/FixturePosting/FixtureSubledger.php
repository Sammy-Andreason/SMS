<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\FixturePosting;

use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SubledgerCheck;
use App\Modules\Ledger\Contracts\SubledgerChecks;

/**
 * The fixture module's subledger, as Fees' will be (plan N9): what each student owes by the fixture's own record
 * ($owed, chhetrum by student id), tied to Fees receivable per student in both directions (one read of every
 * student's balance, PartyBalances::balances). install() binds and tags it in this
 * test's application, so ledger:verify runs it.
 */
final class FixtureSubledger implements SubledgerCheck, SubledgerChecks
{
    public const string CHECK = 'fixture.receivable_per_student';

    /** @var array<string, int> */
    public array $owed = [];

    public static function install(): self
    {
        $subledger = new self;
        app()->instance(self::class, $subledger);
        app()->tag([self::class], SubledgerChecks::TAG);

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
        // Both ways: every student of the record, and every student with a balance the record may not know of.
        $balances = app(PartyBalances::class)->balances('fees.receivable', PartyKind::Student);
        $findings = [];
        foreach (array_keys($this->owed + $balances) as $studentId) {
            $owed = $this->owed[$studentId] ?? 0;
            $balance = isset($balances[$studentId]) ? $balances[$studentId]->chhetrum : 0;
            if ($balance !== $owed) {
                $findings[] = new Finding(self::CHECK, "Student {$studentId} owes {$owed} by the fixture's record, {$balance} on Fees receivable.");
            }
        }

        return $findings;
    }
}
