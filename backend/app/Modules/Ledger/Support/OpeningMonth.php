<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * Whether the ledger's opening balances may still change (design 3.16; plan L4): only while the switch-over month
 * (D46) is open. The one rule, asked by SaveOpeningFigures, PostOpeningJournal, ReverseJournal (of the opening
 * journal) and the screen; each Action refuses with its own key.
 */
final readonly class OpeningMonth
{
    public function __construct(private BooksSetup $books, private Periods $periods) {}

    /** The switch-over date; null before Books setup. */
    public function switchOver(): ?CarbonImmutable
    {
        return $this->books->switchOverDate();
    }

    /** Whether the opening balances are locked: no switch-over date yet, or its month not open. */
    public function isLocked(): bool
    {
        $switchOver = $this->switchOver();

        return $switchOver === null || ! $this->periods->isOpen($switchOver);
    }

    /**
     * The switch-over date with its month held FOR SHARE until the transaction ends (it cannot be closed under the
     * caller); null when the month is closed (or not in the books). Refused before Books setup
     * (`form`, `ledger.books.not_set_up`).
     */
    public function lockOpen(): ?CarbonImmutable
    {
        $switchOver = $this->switchOver() ?? throw new FieldError('form', 'ledger.books.not_set_up');

        try {
            $this->periods->lockOpen($switchOver);
        } catch (PostingRefused) {
            return null;
        }

        return $switchOver;
    }
}
