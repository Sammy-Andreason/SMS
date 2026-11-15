<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\FixturePosting\Actions;

use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Database\Transactions;
use Carbon\CarbonImmutable;

/**
 * Voids a fixture document by reversing its journal through the Poster, in its own transaction (the money property
 * harness's reverse operation). Voiding it again returns the same reversal.
 */
final readonly class ReverseFixtureDocument
{
    public const string EVENT = 'voided';

    public function __construct(private Poster $poster) {}

    public function handle(JournalRef $journal, ?CarbonImmutable $date, string $reason): JournalRef
    {
        return Transactions::run(fn (): JournalRef => $this->poster->reverse($journal, $date, $reason, self::EVENT));
    }
}
