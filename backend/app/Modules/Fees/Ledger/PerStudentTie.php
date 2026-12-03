<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SubledgerCheck;
use App\Platform\Money\Money;
use Closure;

/**
 * One of Fees' tie-outs (FeesSubledgerChecks): every student's balance on the control account `$mapping` equals what
 * Fees says they have there (`$fees`, by student id), in both directions, from one read of each. Where Books setup is
 * not complete it fails closed: a finding when Fees holds anything at all (`$any`). Each disagreement is the message
 * `$differs`, with `:student`, `:balance` and Fees' own figure as `:{$placeholder}`.
 */
final readonly class PerStudentTie implements SubledgerCheck
{
    /**
     * @param  Closure(): bool  $any
     * @param  Closure(): array<string, Money>  $fees
     */
    public function __construct(
        private string $name,
        private string $mapping,
        private string $differs,
        private string $placeholder,
        private Closure $any,
        private Closure $fees,
        private PartyBalances $balances,
        private BooksSetup $books,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function run(): array
    {
        // Fail closed: with no books there are no balances to tie to, so what Fees holds there is a finding of its own.
        if (! $this->books->isComplete()) {
            return ($this->any)() ? [new Finding($this->name, (string) __('fees.verify.books_not_set_up'))] : [];
        }

        $balances = $this->balances->balances($this->mapping, PartyKind::Student);
        $held = ($this->fees)();

        $findings = [];
        foreach (array_keys($held + $balances) as $studentId) {
            $expected = $held[$studentId] ?? Money::zero();
            $balance = $balances[$studentId] ?? Money::zero();
            if (! $balance->equals($expected)) {
                $findings[] = new Finding($this->name, (string) __($this->differs, [
                    'student' => (string) $studentId, $this->placeholder => $expected->format(), 'balance' => $balance->format(),
                ]));
            }
        }

        return $findings;
    }
}
