<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * One item of a month's close checklist (design 3.12): whether it passed, and whether a failure blocks the close
 * ($blocks) or only warns.
 */
final readonly class CloseCheckResult
{
    public function __construct(
        public string $name,
        public bool $passed,
        public bool $blocks,
        public ?string $message = null,
    ) {}
}
