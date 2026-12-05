<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\ModuleReadiness;

/**
 * Payables' readiness (`switch.readiness`), whoever switches it on: not until the ledger's Books setup is complete
 * (`payables.start.books_not_set_up`), and not while the accounts payable or tax deducted mapping points at no live
 * account (`payables.start.mapping_missing`), as every bill and payment posts to them.
 */
final readonly class PayablesReady implements ModuleReadiness
{
    /** The mapping keys Payables posts to (the standard chart: 2000 and 2200). */
    public const string PAYABLE = 'payables.payable';

    public const string TAX_WITHHELD = 'payables.tax_withheld';

    public function __construct(private BooksSetup $books, private ChartAccounts $accounts) {}

    /** Whether Books setup is complete (the start page's first question). */
    public function booksComplete(): bool
    {
        return $this->books->isComplete();
    }

    public function refusal(): ?FieldError
    {
        return match (true) {
            ! $this->booksComplete() => new FieldError('module', 'payables.start.books_not_set_up'),
            count($this->accounts->idsForMappings([self::PAYABLE, self::TAX_WITHHELD])) !== 2 => new FieldError('module', 'payables.start.mapping_missing'),
            default => null,
        };
    }
}
