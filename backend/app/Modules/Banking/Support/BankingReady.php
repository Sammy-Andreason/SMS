<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\ModuleReadiness;

/**
 * Banking's readiness (`switch.readiness`), whoever switches it on: not until the ledger's Books setup is complete
 * (`banking.start.books_not_set_up`), and not while the bank charges or bank interest mapping points at no live account
 * (`banking.start.mapping_missing`), as a bank adjustment posts to them by default.
 */
final readonly class BankingReady implements ModuleReadiness
{
    /** The mapping keys of a bank adjustment's default counter account (the standard chart: 5460 and 4210). */
    public const array MAPPINGS = ['banking.charges', 'banking.interest'];

    public function __construct(private BooksSetup $books, private ChartAccounts $accounts) {}

    /** Whether Books setup is complete (the start page's first question). */
    public function booksComplete(): bool
    {
        return $this->books->isComplete();
    }

    public function refusal(): ?FieldError
    {
        return match (true) {
            ! $this->booksComplete() => new FieldError('module', 'banking.start.books_not_set_up'),
            count($this->accounts->idsForMappings(self::MAPPINGS)) !== count(self::MAPPINGS) => new FieldError('module', 'banking.start.mapping_missing'),
            default => null,
        };
    }
}
