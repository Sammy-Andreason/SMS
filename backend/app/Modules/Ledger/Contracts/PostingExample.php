<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * One worked example of a posting recipe for the accountant to read (design 10.5): its code as printed (P11), its
 * title and explanation (already translated), the real recipe's request for a made-up document, and how a party line
 * names its party ("the supplier").
 */
final readonly class PostingExample
{
    public function __construct(
        public string $code,
        public string $title,
        public string $explanation,
        public PostingRequest $request,
        public string $party = '',
    ) {}
}
