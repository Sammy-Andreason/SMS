<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use Carbon\CarbonImmutable;

/** A posted journal as a module keeps it: its id, its number and the date it was posted on. */
final readonly class JournalRef
{
    public function __construct(
        public string $id,
        public string $journalNo,
        public CarbonImmutable $entryDate,
    ) {}
}
