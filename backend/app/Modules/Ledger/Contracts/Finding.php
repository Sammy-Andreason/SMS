<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * One thing ledger:verify found wrong with the books: the check that found it (`ledger.unbalanced`, or a module's
 * own check such as `fees.receivable_per_student`) and what it found, in words for the accountant. A Contracts
 * class, so a module's SubledgerCheck can report one without reaching into the Ledger (plan N9).
 */
final readonly class Finding
{
    public function __construct(
        public string $check,
        public string $message,
    ) {}

    /** The finding on one line, as ledger:verify prints it: `[check] message`. */
    public function line(): string
    {
        return "[{$this->check}] {$this->message}";
    }
}
