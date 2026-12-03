<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use Carbon\CarbonImmutable;

/**
 * A financial year of the receipt register, read once (simplify #5): its name, its first and last day, how many
 * numbers the receipt counter issued in it, and the patterns its receipts may be numbered in (each a PostgreSQL
 * regex with the year filled in, the current pattern first: ReceiptRegister::patterns()).
 */
final readonly class RegisterYear
{
    /** @param  list<string>  $patterns */
    public function __construct(
        public string $name,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public int $issued,
        public array $patterns,
    ) {}
}
