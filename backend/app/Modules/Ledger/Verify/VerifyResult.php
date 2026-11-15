<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Verify;

use App\Modules\Ledger\Contracts\Finding;

/** What one run of ledger:verify found: nothing, when the books are right. */
final readonly class VerifyResult
{
    /** @param  list<Finding>  $findings */
    public function __construct(private array $findings) {}

    public function passed(): bool
    {
        return $this->findings === [];
    }

    /** @return list<Finding> */
    public function findings(): array
    {
        return $this->findings;
    }

    /**
     * Each finding on one line (Finding::line()).
     *
     * @return list<string>
     */
    public function lines(): array
    {
        return array_map(fn (Finding $finding): string => $finding->line(), $this->findings);
    }
}
